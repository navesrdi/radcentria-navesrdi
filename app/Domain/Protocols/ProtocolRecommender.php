<?php

namespace App\Domain\Protocols;

use Anthropic\Client;
use App\Domain\Agent\AgentRunner;
use App\Domain\Agent\BudgetGuard;
use App\Domain\Agent\LaravelHttpTransport;
use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Orders\OrderCaseCheck;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\ClinicalGuard;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Protocol;
use App\Models\User;
use App\Support\Locale;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Marie's protocol recommendation (AI-first, human-decided).
 *
 * 0. Only in pertinent states (protocol review, escalated, hold, information required); otherwise "not_applicable".
 * 1. Deterministic candidates: the institution's catalog filtered by the case's modality and region; each candidate is
 *    checked for compatibility (contrast vs the order and the exam) by the same rules the guard uses. Only APPROVED and
 *    fully compatible protocols ("match") can be recommended; incompatible approved ones are listed separately as
 *    possible modifications (a radiologist's documented decision); DRAFT ones are listed but never selectable.
 *    No compatible protocol: clear abstention, no model call.
 * 2. AI: the model reads the clinical context and picks ONE compatible protocol (strict enum) or none, with a short
 *    rationale. Its answer is validated server-side: a code outside the enum, or text contradicting deterministic facts
 *    (contrast, open points), is rejected and the deterministic suggestion is used, labeled as such.
 * 3. Cached per case version + state + safety facts + order revision + catalog revision; one generation per key at a
 *    time (cache lock); AI results kept a day, fallbacks two minutes (re-evaluate can retry after a transient failure).
 * It never approves, assigns, authorizes contrast, invents a protocol, parameters or references, or hides a blocker.
 */
class ProtocolRecommender
{
    public function __construct(
        private readonly BudgetGuard $budget,
        private readonly ClinicalGuard $guard,
        private readonly FactService $facts,
    ) {}

    /** Case states in which a protocol recommendation is pertinent (a radiologist is choosing or re-choosing). */
    public const STATES = [CaseState::ProtocolReview, CaseState::Escalated, CaseState::Hold, CaseState::InformationRequired];

    /** Seconds a request waits for a concurrent generation of the same key before answering rule-based. */
    public static int $lockWait = 5;

    public function for(ImagingCase $case, User $user, bool $refresh = false): array
    {
        if (! in_array($case->state, self::STATES, true)) {
            return ['status' => 'not_applicable', 'origin' => 'deterministic', 'recommended' => null, 'rationale' => '', 'factors' => [], 'pending' => [], 'safety' => [],
                'alternatives' => [], 'modificationOptions' => [], 'caseVersion' => $case->version, 'model' => null, 'cached' => false];
        }
        $region = ExamCatalog::regionFor($case);
        $order = ImagingOrder::where('imaging_case_id', $case->id)->whereNotIn('status', OrderCaseCheck::INACTIVE)->latest('id')->first();
        $orderContrast = $order ? OrderCaseCheck::value($order, 'contrast_requested') : null;
        $indication = ($order ? OrderCaseCheck::value($order, 'indication') : null) ?? $case->clinical_indication;

        $catalog = Protocol::where('institution_id', $case->institution_id)->where('modality', $case->modality)->orderBy('code')->get();
        $catalogRevision = [$catalog->count(), (string) $catalog->max('updated_at')];
        $all = $catalog->filter(fn ($p) => $region === null || strcasecmp((string) $p->body_region, $region) === 0)->values();
        $candidates = $all->map(function (Protocol $p) use ($case, $orderContrast) {
            $examOk = ExamCatalog::incompatibility($case, $p) === null;
            $orderOk = $orderContrast === null || OrderCaseCheck::contrastMatches($orderContrast, $p->contrast);

            return [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'contrast' => $p->contrast, 'status' => $p->status,
                'selectable' => $p->isActive(), 'standingEligible' => (bool) $p->standing_eligible, 'indications' => (string) $p->indications,
                // "match" = APPROVED and fully compatible with the request (modality, region, contrast of order and exam).
                'fit' => ! $p->isActive() ? 'inactive' : ($examOk && $orderOk ? 'match' : 'needs_modification'),
            ];
        })->all();
        $matches = array_values(array_filter($candidates, fn ($c) => $c['fit'] === 'match'));
        $modifications = array_values(array_filter($candidates, fn ($c) => $c['fit'] === 'needs_modification'));

        $findings = $this->guard->unresolvedFindings($case);
        $orderIssues = $this->guard->orderBlockers($case);
        $pending = array_values(array_unique(array_merge(
            array_map(fn ($f) => trim((string) $f['message']), $findings),
            array_map(fn ($b) => preg_replace('/^Linked order [^:]+: /', '', $b), $orderIssues),
        )));
        $status = match (true) {
            $matches === [] => $orderIssues !== [] ? 'needs_info' : 'no_match',
            $findings !== [] || $orderIssues !== [] => 'needs_review',
            default => 'ready_for_review',
        };

        $fingerprint = hash('sha256', json_encode([
            $case->version, $case->state->value, ClinicalGuard::factsFingerprint($case), $order?->id, $order?->version, $order?->material_revision,
            array_column($candidates, 'code'), array_column($candidates, 'status'), array_column($candidates, 'contrast'), $catalogRevision, app()->getLocale(), $status,
        ]));
        $cacheKey = 'protorec:'.$case->id.':'.$fingerprint;
        $cached = Cache::get($cacheKey);
        // "Re-evaluate" (refresh=1) bypasses a cached result at most once per minute per key (rate guard); fallbacks also
        // expire on their own after two minutes.
        $bypass = $refresh && $cached !== null && Cache::add('protorec-refresh:'.$case->id.':'.$fingerprint, 1, 60);
        if ($cached && ! $bypass) {
            return $cached + ['cached' => true];
        }

        $deterministic = $this->deterministic($case, $region, $order, $orderContrast, $indication, $candidates, $matches, $modifications, $pending, $status);
        // No compatible approved protocol: clear abstention, no model call.
        if ($matches === [] || ! config('radcentria.ai.api_key')) {
            Cache::put($cacheKey, $deterministic, now()->addMinutes(2));

            return $deterministic + ['cached' => false];
        }

        // One generation per key at a time; a concurrent request waits briefly, then answers rule-based (no second call).
        $lock = Cache::lock('protorec-lock:'.$case->id.':'.$fingerprint, 30);
        try {
            $lock->block(self::$lockWait);
        } catch (LockTimeoutException) {
            return $deterministic + ['cached' => false, 'busy' => true];
        }
        try {
            if (! $bypass && ($cached = Cache::get($cacheKey))) {
                return $cached + ['cached' => true];
            }
            $result = $this->withAi($case, $user, $fingerprint, $deterministic, $candidates, $matches, $indication, $orderContrast, $findings, $orderIssues, $pending);
            // AI results live a day; rule-based fallbacks only briefly, so a transient failure can be re-evaluated.
            Cache::put($cacheKey, $result, $result['origin'] === 'ai' ? now()->addDay() : now()->addMinutes(2));

            return $result + ['cached' => false];
        } finally {
            $lock->release();
        }
    }

    private function deterministic(ImagingCase $case, ?string $region, ?ImagingOrder $order, ?string $orderContrast, ?string $indication, array $candidates, array $matches, array $modifications, array $pending, string $status): array
    {
        $pick = $matches[0] ?? null;
        $requestedContrast = $orderContrast !== null ? OrderCaseCheck::orderContrastLabel($orderContrast) : OrderCaseCheck::contrastLabel($case->contrast);
        $selectable = array_filter($candidates, fn ($c) => $c['selectable']);

        return [
            'status' => $status,
            'origin' => 'deterministic',
            'recommended' => $pick ? $this->public($pick) : null,
            'rationale' => $this->deterministicRationale($case, $region, $requestedContrast, $pick !== null, $selectable !== [], $modifications !== []),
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
            'alternatives' => $this->alternatives($candidates, $pick),
            'modificationOptions' => array_values(array_map(fn ($c) => $this->public($c), $modifications)),
            'caseVersion' => $case->version,
            'model' => null,
        ];
    }

    private function deterministicRationale(ImagingCase $case, ?string $region, string $requestedContrast, bool $hasPick, bool $anySelectable, bool $anyModification): string
    {
        $args = ['modality' => $case->modality, 'region' => $region ?? '?', 'contrast' => $requestedContrast];
        if ($hasPick) {
            return __('Matches the requested exam (:modality, :region) with :contrast.', $args);
        }
        if (! $anySelectable) {
            return __('No approved protocol in this institution matches this exam. A radiologist must decide how to proceed.');
        }

        return __('No approved protocol matches the request as stated: clarify the order or document a protocol modification.')
            .($anyModification ? ' '.__('The request is :modality, :region with :contrast; the approved protocols for this exam differ from it.', $args) : '');
    }

    /** Other compatible approved protocols and non-approved library entries (shown as not selectable); never modifications. */
    private function alternatives(array $candidates, ?array $pick): array
    {
        return array_values(array_map(fn ($c) => $this->public($c), array_filter($candidates,
            fn ($c) => $c['fit'] !== 'needs_modification' && (! $pick || $c['id'] !== $pick['id']))));
    }

    private function withAi(ImagingCase $case, User $user, string $fingerprint, array $result, array $candidates, array $matches, ?string $indication, ?string $orderContrast, array $findings, array $orderIssues, array $pending): array
    {
        if ($this->budget->liveBlockedReason($user)) {
            return $result;
        }
        // A fresh reservation per attempt (the lock already prevents duplicates), so a failed attempt can be retried.
        $reservation = 'protorec:'.$case->id.':'.substr($fingerprint, 0, 16).':'.strtolower((string) Str::ulid());
        if (! $this->budget->reserve($reservation, 'marie', $user, $case->sandbox_key)) {
            return $result;
        }
        try {
            $ai = $this->callModel($case, $matches, $indication, $orderContrast, $findings, $orderIssues);
            $this->budget->markSent($reservation);
        } catch (Throwable $e) {
            $this->budget->markFailed($reservation);
            report($e);

            return $result;
        }
        $code = (string) ($ai['protocol_code'] ?? '');
        $pick = collect($matches)->firstWhere('code', $code);
        if (! $ai || ($code !== 'none' && ! $pick)) {
            return $result; // outside the compatible approved candidates: rejected
        }
        $clean = fn (string $s) => AgentRunner::stripCodes(mb_substr(trim($s), 0, 400))[0];
        $rationale = $clean((string) ($ai['rationale'] ?? ''));
        $expected = $orderContrast ?? match ($case->contrast) {
            'iv_iodinated' => 'iodinated', 'iv_gadolinium' => 'gadolinium', 'none' => 'none', default => null,
        };
        // Text contradicting deterministic facts (contrast, open points) is rejected: the rule-based result stands.
        if ($rationale === '' || self::contradictsContrast($rationale, $expected) || ($pending !== [] && self::claimsNothingPending($rationale))) {
            return $result;
        }
        $consistent = fn (string $f) => $f !== '' && ! self::contradictsContrast($f, $expected) && ! ($pending !== [] && self::claimsNothingPending($f));
        $result['origin'] = 'ai';
        $result['model'] = (string) config('radcentria.ai.model');
        $result['recommended'] = $pick ? $this->public($pick) : null;
        $result['rationale'] = $rationale;
        $result['factors'] = array_values(array_slice(array_filter(array_map($clean, array_filter((array) ($ai['factors'] ?? []), 'is_string')), $consistent), 0, 4));
        $result['safety'] = array_values(array_slice(array_filter(array_map($clean, array_filter((array) ($ai['safety'] ?? []), 'is_string'))), 0, 3));
        $result['alternatives'] = $this->alternatives($candidates, $pick);

        return $result;
    }

    /** True when the text asserts a contrast other than the one the order (or exam) states. Simple multilingual keywords. */
    public static function contradictsContrast(string $text, ?string $expected): bool
    {
        $none = '/\b(without|non|no|sem|sin)[- ]+(iv\s+|intravenous\s+|medio\s+de\s+)?contrast[e]?\b(?!\s*(allerg|alerg|reaction|reac|history|hist))|\bun-?enhanced\b|\bnon[- ]?enhanced\b|\bnoncontrast\b/iu';
        $iodine = '/\b(iodinated|iodine|iodado|iodo|yodado|yodo)\b/iu';
        $gado = '/\b(gadolinium|gadol[ií]nio|gadolinio|gbca)\b/iu';
        $with = '/\b(with|com|con)\s+(iv\s+|intravenous\s+)?contrast[e]?\b|\bcontrast[- ]enhanced\b|\bcontrastad[oa]\b/iu';

        return match ($expected) {
            'none' => (bool) preg_match($with, $text),
            'iodinated' => (bool) (preg_match($none, $text) || preg_match($gado, $text)),
            'gadolinium' => (bool) (preg_match($none, $text) || preg_match($iodine, $text)),
            default => false,
        };
    }

    /** True when the text claims there is nothing open (checked only when deterministic open points exist). */
    public static function claimsNothingPending(string $text): bool
    {
        return (bool) preg_match('/\b(no|without|zero)\s+(open\s+|outstanding\s+|pending\s+|safety\s+)?(findings|issues|concerns|blockers|problems|points)\b|\bnothing\s+(is\s+)?(pending|open|to\s+review|outstanding)\b|\ball\s+(good|clear|set)\b|\bready\b|\bsem\s+(pend[eê]ncias|achados|problemas)\b|\bnenhum[a]?\s+(pend[eê]ncia|achado|problema)\b|\bpronto\b|\bsin\s+(pendientes|hallazgos|problemas)\b|\bning[uú]n\s+(pendiente|hallazgo|problema)\b|\blisto\b/iu', $text);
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
        // Only APPROVED protocols fully compatible with the request are offered: a modification is never the model's call.
        $codes = array_values(array_map(fn ($c) => $c['code'], $candidates));
        $context = [
            'exam' => ['modality' => $case->modality, 'region' => ExamCatalog::regionFor($case), 'contrast' => $case->contrast, 'name' => $case->exam_name],
            'indication' => $indication, 'orderContrast' => $orderContrast,
            'candidates' => array_map(fn ($c) => ['code' => $c['code'], 'name' => $c['name'], 'contrast' => $c['contrast'], 'indications' => mb_substr($c['indications'], 0, 300)], $candidates),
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
            system: [['type' => 'text', 'text' => "You are Marie, the AI assistant of RadCentria (synthetic research prototype). Recommend ONE protocol for a radiologist to review, chosen ONLY from the institutional candidates provided (use their exact code), or \"none\" if no candidate fits. All candidates are approved and compatible with the requested exam and contrast. Base the choice on the clinical indication, the order and the safety facts. Never invent protocols, scanner parameters, doses or references; never approve, clear contrast or authorize the exam: a human decides. If there are open findings or order issues, say what must be reviewed. Write in {$language}: rationale in at most 45 words, plain clinical language, no rule ids or internal codes; factors (at most 4) and safety items (at most 3) as short clinical phrases. Never mention internal field names or words such as \"candidate\"; say it in clinical terms (e.g. \"matches the requested contrast\"). Never state a contrast different from the order, and never say there are no open findings or issues when some are listed. Call the tool once."]],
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
