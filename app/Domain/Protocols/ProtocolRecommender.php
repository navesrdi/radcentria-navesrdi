<?php

namespace App\Domain\Protocols;

use Anthropic\Client;
use App\Domain\Agent\AgentRunner;
use App\Domain\Agent\BudgetGuard;
use App\Domain\Agent\LaravelHttpTransport;
use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Orders\OrderCaseCheck;
use App\Domain\Workflow\ClinicalGuard;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Protocol;
use App\Models\User;
use App\Support\Locale;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Marie's protocol recommendation (AI-first, human-decided).
 *
 * 1. Deterministic candidates: the institution's catalog filtered by the case's modality and region; each candidate is
 *    checked for compatibility (contrast vs the order and the exam) by the same rules the guard uses. DRAFT protocols
 *    (not APPROVED) are listed but never recommended.
 * 2. AI: the model reads the clinical context (indication, order, verified facts, open findings) and picks ONE of the
 *    compatible candidates (or none) with a short rationale. Its choice is validated server-side: a code outside the
 *    candidates is rejected and the deterministic suggestion is used, labeled as such.
 * 3. Cached per case version + safety-fact fingerprint + order revision + candidates (no call when nothing changed).
 * It never approves, assigns, authorizes contrast, invents a protocol, parameters or references, or hides a blocker.
 */
class ProtocolRecommender
{
    public function __construct(
        private readonly BudgetGuard $budget,
        private readonly ClinicalGuard $guard,
        private readonly FactService $facts,
    ) {}

    public function for(ImagingCase $case, User $user): array
    {
        $region = ExamCatalog::regionFor($case);
        $order = ImagingOrder::where('imaging_case_id', $case->id)->whereNotIn('status', OrderCaseCheck::INACTIVE)->latest('id')->first();
        $orderContrast = $order ? OrderCaseCheck::value($order, 'contrast_requested') : null;
        $indication = ($order ? OrderCaseCheck::value($order, 'indication') : null) ?? $case->clinical_indication;

        $all = Protocol::where('institution_id', $case->institution_id)->where('modality', $case->modality)->orderBy('code')->get()
            ->filter(fn ($p) => $region === null || strcasecmp((string) $p->body_region, $region) === 0)->values();
        $candidates = $all->map(function (Protocol $p) use ($case, $orderContrast) {
            $examOk = ExamCatalog::incompatibility($case, $p) === null;
            $orderOk = $orderContrast === null || OrderCaseCheck::contrastMatches($orderContrast, $p->contrast);

            return [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'contrast' => $p->contrast, 'status' => $p->status,
                'selectable' => $p->isActive(), 'standingEligible' => (bool) $p->standing_eligible, 'indications' => (string) $p->indications,
                'fit' => ! $p->isActive() ? 'inactive' : ($examOk && $orderOk ? 'match' : 'needs_modification'),
            ];
        })->all();
        $matches = array_values(array_filter($candidates, fn ($c) => $c['fit'] === 'match'));
        $selectable = array_values(array_filter($candidates, fn ($c) => $c['selectable']));

        $findings = $this->guard->unresolvedFindings($case);
        $orderIssues = $this->guard->orderBlockers($case);
        $pending = array_values(array_unique(array_merge(
            array_map(fn ($f) => trim((string) $f['message']), $findings),
            array_map(fn ($b) => preg_replace('/^Linked order [^:]+: /', '', $b), $orderIssues),
        )));
        $status = match (true) {
            $selectable === [] => 'no_match',
            $orderIssues !== [] && $matches === [] => 'needs_info',
            $findings !== [] || $orderIssues !== [] => 'needs_review',
            default => 'ready_for_review',
        };

        $fingerprint = hash('sha256', json_encode([
            $case->version, ClinicalGuard::factsFingerprint($case), $order?->id, $order?->version, $order?->material_revision,
            array_column($candidates, 'code'), array_column($candidates, 'status'), app()->getLocale(), $status,
        ]));
        $cacheKey = 'protorec:'.$case->id.':'.$fingerprint;
        if ($cached = Cache::get($cacheKey)) {
            return $cached + ['cached' => true];
        }

        $deterministic = $matches[0] ?? null;
        $requestedContrast = $orderContrast !== null ? OrderCaseCheck::orderContrastLabel($orderContrast) : OrderCaseCheck::contrastLabel($case->contrast);
        $result = [
            'status' => $status,
            'origin' => 'deterministic',
            'recommended' => $deterministic ? $this->public($deterministic) : null,
            'rationale' => $deterministic
                ? __('Matches the requested exam (:modality, :region) with :contrast.', ['modality' => $case->modality, 'region' => $region ?? '?', 'contrast' => $requestedContrast])
                : ($selectable === [] ? __('No approved protocol in this institution matches this exam. A radiologist must decide how to proceed.') : __('No approved protocol matches the request as stated: clarify the order or document a protocol modification.')),
            'factors' => array_values(array_filter([
                $indication ? __('Indication: :ind', ['ind' => mb_substr((string) $indication, 0, 140)]) : null,
                match (true) {
                    $orderContrast !== null => __('Order states: :c', ['c' => OrderCaseCheck::orderContrastLabel($orderContrast)]),
                    $order !== null => __('Contrast not stated in the order'),
                    default => __('Requested exam: :c', ['c' => OrderCaseCheck::contrastLabel($case->contrast)]),
                },
            ])),
            'pending' => $pending,
            'safety' => [],
            'alternatives' => array_values(array_map(fn ($c) => $this->public($c), array_filter($candidates, fn ($c) => ! $deterministic || $c['id'] !== $deterministic['id']))),
            'caseVersion' => $case->version,
            'model' => null,
        ];

        // AI only when there is something to choose and a human-readable rationale adds value.
        if ($selectable !== [] && config('radcentria.ai.api_key')) {
            $reservation = 'protorec:'.$case->id.':'.substr($fingerprint, 0, 16);
            if (! $this->budget->liveBlockedReason($user) && $this->budget->reserve($reservation, 'marie', $user, $case->sandbox_key)) {
                try {
                    $ai = $this->callModel($case, $candidates, $indication, $orderContrast, $findings, $orderIssues);
                    $this->budget->markSent($reservation);
                    $pick = $ai ? collect($candidates)->firstWhere('code', $ai['protocol_code'] ?? '') : null;
                    if ($ai && (($ai['protocol_code'] ?? '') === 'none' || ($pick && $pick['selectable']))) {
                        $clean = fn (string $s) => AgentRunner::stripCodes(mb_substr(trim($s), 0, 400))[0];
                        $result['origin'] = 'ai';
                        $result['model'] = (string) config('radcentria.ai.model');
                        $result['recommended'] = $pick ? $this->public($pick) : null;
                        $result['rationale'] = $clean((string) ($ai['rationale'] ?? ''));
                        $result['factors'] = array_values(array_slice(array_map($clean, array_filter((array) ($ai['factors'] ?? []), 'is_string')), 0, 4));
                        $result['safety'] = array_values(array_slice(array_map($clean, array_filter((array) ($ai['safety'] ?? []), 'is_string')), 0, 3));
                        if ($pick && $pick['fit'] === 'needs_modification') {
                            $result['safety'][] = __('This protocol differs from the order (contrast): only a radiologist\'s documented protocol modification can use it.');
                        }
                        $result['alternatives'] = array_values(array_map(fn ($c) => $this->public($c), array_filter($candidates, fn ($c) => ! $pick || $c['id'] !== $pick['id'])));
                    }
                } catch (Throwable $e) {
                    $this->budget->markFailed($reservation);
                    report($e);
                }
            }
        }
        // Deterministic blockers are never softened by the model.
        if ($pending !== [] && $result['status'] === 'ready_for_review') {
            $result['status'] = 'needs_review';
        }
        Cache::put($cacheKey, $result, now()->addDay());

        return $result + ['cached' => false];
    }

    private function public(array $c): array
    {
        return ['id' => $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'contrast' => $c['contrast'], 'status' => $c['status'], 'fit' => $c['fit'], 'selectable' => $c['selectable'], 'standingEligible' => $c['standingEligible']];
    }

    private function callModel(ImagingCase $case, array $candidates, ?string $indication, ?string $orderContrast, array $findings, array $orderIssues): ?array
    {
        $current = $this->facts->current($case);
        $facts = collect($current)->filter(fn ($f) => FactCatalog::isSafety($f->key))
            ->map(fn ($f) => FactCatalog::get($f->key)['label'].': '.$f->value.($f->unit ? ' '.$f->unit : '').' ('.$f->source_type->value.')')->values()->all();
        $codes = array_values(array_map(fn ($c) => $c['code'], array_filter($candidates, fn ($c) => $c['selectable'])));
        $context = [
            'exam' => ['modality' => $case->modality, 'region' => ExamCatalog::regionFor($case), 'contrast' => $case->contrast, 'name' => $case->exam_name],
            'indication' => $indication, 'orderContrast' => $orderContrast,
            'candidates' => array_map(fn ($c) => ['code' => $c['code'], 'name' => $c['name'], 'contrast' => $c['contrast'], 'indications' => mb_substr($c['indications'], 0, 300), 'fit' => $c['fit'], 'selectable' => $c['selectable']], $candidates),
            'safetyFacts' => $facts,
            'openFindings' => array_map(fn ($f) => $f['message'], $findings),
            'orderIssues' => $orderIssues,
        ];
        $language = Locale::languageName();
        $client = new Client(
            apiKey: (string) config('radcentria.ai.api_key'),
            requestOptions: ['transporter' => new LaravelHttpTransport((float) config('radcentria.ai.timeout')), 'timeout' => (float) config('radcentria.ai.timeout'), 'maxRetries' => 0],
        );
        $response = $client->beta->messages->create(
            maxTokens: 1200,
            model: (string) config('radcentria.ai.model'),
            system: [['type' => 'text', 'text' => "You are Marie, the AI assistant of RadCentria (synthetic research prototype). Recommend ONE protocol for a radiologist to review, chosen ONLY from the institutional candidates provided (use their exact code), or \"none\" if no candidate fits. Prefer a candidate whose fit is \"match\". Base the choice on the clinical indication, the order and the safety facts. Never invent protocols, scanner parameters, doses or references; never approve, clear contrast or authorize the exam: a human decides. If there are open findings or order issues, say what must be reviewed. Write in {$language}: rationale in at most 45 words, plain clinical language, no rule ids or internal codes; factors (at most 4) and safety items (at most 3) as short clinical phrases. Never mention internal field names or words such as \"fit\", \"match\", \"candidate\" or \"selectable\"; say it in clinical terms (e.g. \"matches the requested contrast\"). Call the tool once."]],
            tools: [[
                'name' => 'recommend_protocol',
                'description' => 'Return the recommended protocol (one of the candidate codes, or none) with a short rationale.',
                'strict' => true,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'protocol_code' => ['type' => 'string', 'enum' => array_merge($codes, ['none'])],
                        'rationale' => ['type' => 'string'],
                        'factors' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'safety' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['protocol_code', 'rationale', 'factors', 'safety'],
                    'additionalProperties' => false,
                ],
            ]],
            toolChoice: ['type' => 'auto'],
            messages: [['role' => 'user', 'content' => [['type' => 'text', 'text' => "<<CASE_CONTEXT>>\n".json_encode($context, JSON_UNESCAPED_UNICODE)."\n<<END_CASE_CONTEXT>>"]]]],
            outputConfig: ['effort' => config('radcentria.ai.effort')],
        );
        foreach ($response->content as $block) {
            $b = $block->jsonSerialize();
            if (($b['type'] ?? null) === 'tool_use' && ($b['name'] ?? null) === 'recommend_protocol') {
                return is_array($b['input'] ?? null) ? $b['input'] : null;
            }
        }

        return null;
    }
}
