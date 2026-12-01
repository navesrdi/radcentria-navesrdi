<?php

namespace App\Domain\Agent;

use Anthropic\Client;
use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Evidence\EvidenceCatalog;
use App\Models\AgentMessage;
use App\Models\AgentRun;
use App\Models\CaseMessage;
use App\Models\ImagingCase;
use App\Models\User;
use Throwable;

/**
 * Step runner: each HTTP request makes at most ONE model call, executes any requested tools (DB-only),
 * stores the messages and returns the run state. The client calls step() until the run finishes.
 * Keeps every request well below shared hosting's PHP time limit and makes the agent's work visible.
 */
class AgentRunner
{
    public const MAX_STEPS = 6;

    public const MAX_TOKENS = 2048;

    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private const URGENT_PATTERN = '/(can\'?t breathe|cannot breathe|trouble breathing|difficulty breathing|hard to breathe|short(ness)? of breath|chest pain|throat (is )?(swelling|closing|tight)|swollen (throat|lips|tongue|face)|(lips|tongue|face) (is |are )?swelling|faint(ed|ing)?|passing out|passed out|anaphyla|falta de ar|dor no peito)/i';

    public function __construct(
        private readonly AgentTools $tools,
        private readonly OfflineAgent $offline,
        private readonly BudgetGuard $budget,
        private readonly FactService $facts,
    ) {}

    public function start(ImagingCase $case, User $user, string $channel, ?string $message, string $mode = 'chat'): AgentRun
    {
        $isDraft = $mode === 'escalation_draft';
        $text = $isDraft ? Prompts::escalationRequest() : trim((string) $message);

        $blocked = $this->budget->liveBlockedReason();
        $run = AgentRun::create([
            'imaging_case_id' => $case->id,
            'user_id' => $user->id,
            'role' => $user->role->value,
            'channel' => $isDraft ? 'escalation_draft' : $channel,
            'mode' => $blocked ? 'offline' : 'live',
            'status' => 'running',
            'model' => $blocked ? null : ($channel === 'patient' ? config('radcentria.ai.model_fast') : config('radcentria.ai.model')),
            'trace' => [],
        ]);
        AuditLogger::record('agent.run', $user, $case, [$run->channel, $run->mode]);

        if (! $isDraft) {
            CaseMessage::create(['imaging_case_id' => $case->id, 'user_id' => $user->id, 'channel' => $channel, 'author' => 'user', 'body' => mb_substr($text, 0, 1000), 'agent_run_id' => $run->id]);
        }

        // Deterministic safety rule before any model: urgent symptoms from a patient go to the staff, not the queue.
        if ($channel === 'patient' && preg_match(self::URGENT_PATTERN, $text)) {
            return $this->urgentHandoff($run, $case, $user, 'Safety rule matched urgent symptoms (deterministic, not AI)');
        }

        if ($blocked) {
            $this->trace($run, 'guard', 'Offline demo mode', $blocked);

            return $this->offline->run($run, $case, $user, $text, $isDraft);
        }

        AgentMessage::create(['agent_run_id' => $run->id, 'seq' => 1, 'role' => 'user', 'content' => [['type' => 'text', 'text' => mb_substr($text, 0, 2000)]]]);

        return $this->step($run);
    }

    public function step(AgentRun $run): AgentRun
    {
        if ($run->status !== 'running') {
            return $run;
        }
        $case = $run->imagingCase;
        $user = $run->user;
        $channel = $this->toolChannel($run);

        if ($run->steps >= self::MAX_STEPS) {
            return $this->finalize($run, $case, $user, $this->abstain($channel, 'The assistant reached its step limit without a supported answer.'));
        }
        if ($blocked = $this->budget->liveBlockedReason()) {
            $this->trace($run, 'guard', 'Switched to offline demo mode', $blocked);
            $run->update(['mode' => 'offline']);

            return $this->offline->run($run, $case, $user, $this->firstUserText($run), $run->channel === 'escalation_draft');
        }

        $messages = $run->messages()->get()->map(fn ($m) => ['role' => $m->role, 'content' => $m->content])->all();
        $model = $run->model;

        try {
            $this->budget->recordCall();
            $params = [
                'maxTokens' => self::MAX_TOKENS,
                'model' => $model,
                'system' => [['type' => 'text', 'text' => Prompts::system($channel), 'cacheControl' => ['type' => 'ephemeral']]],
                'tools' => $this->tools->definitions($channel),
                'toolChoice' => ['type' => 'auto'],
                'messages' => $messages,
                'outputConfig' => ['effort' => config('radcentria.ai.effort')],
                'cacheControl' => ['type' => 'ephemeral'],
            ];
            // Server-side refusal fallback (Sonnet 5.5); Haiku has no server-side fallback.
            if (str_starts_with((string) $model, 'claude-sonnet')) {
                $params['betas'] = [self::FALLBACK_BETA];
                $params['fallbacks'] = 'default';
            }
            $response = $this->client()->beta->messages->create(...$params);
        } catch (Throwable $e) {
            report($e);
            $this->trace($run, 'error', 'Live AI unavailable — switched to offline demo mode', class_basename($e));
            $run->update(['mode' => 'offline', 'error' => 'live call failed']);

            return $this->offline->run($run, $case, $user, $this->firstUserText($run), $run->channel === 'escalation_draft');
        }

        $run->increment('steps');
        $run->increment('input_tokens', (int) ($response->usage->inputTokens ?? 0) + (int) ($response->usage->cacheReadInputTokens ?? 0) + (int) ($response->usage->cacheCreationInputTokens ?? 0));
        $run->increment('output_tokens', (int) ($response->usage->outputTokens ?? 0));
        $this->trace($run, 'model', 'Model call', $model.' · step '.$run->steps);

        $content = array_map(fn ($b) => $b->jsonSerialize(), $response->content);
        $seq = (int) $run->messages()->max('seq') + 1;
        // Stored verbatim (including thinking blocks) so they are passed back unchanged.
        AgentMessage::create(['agent_run_id' => $run->id, 'seq' => $seq, 'role' => 'assistant', 'content' => $content]);

        if ($response->stopReason === 'refusal') {
            return $this->finalize($run, $case, $user, $this->abstain($channel, 'The assistant declined to answer this request. Please consult the care team directly.'));
        }

        $toolUses = array_values(array_filter($content, fn ($b) => ($b['type'] ?? null) === 'tool_use'));
        if ($toolUses === []) {
            $text = trim(implode("\n", array_map(fn ($b) => $b['text'] ?? '', array_filter($content, fn ($b) => ($b['type'] ?? null) === 'text'))));

            return $this->finalize($run, $case, $user, $this->abstain($channel, $text !== '' ? $text : 'No structured answer was produced.', unstructured: true));
        }

        $results = [];
        $final = null;
        foreach ($toolUses as $tu) {
            $name = (string) $tu['name'];
            $input = is_array($tu['input'] ?? null) ? $tu['input'] : [];
            if ($name === 'respond') {
                $final = $input;

                continue;
            }
            if ($name === 'draft_escalation' && in_array('draft_escalation', AgentTools::ALLOWLIST[$channel], true)) {
                $run->update(['final' => array_merge($run->final ?? [], ['draft' => [
                    'reason' => mb_substr((string) ($input['reason'] ?? ''), 0, 600),
                    'question' => mb_substr((string) ($input['question'] ?? ''), 0, 2000),
                ]])]);
            }
            [$result, $label, $detail] = $this->tools->execute($name, $input, $run, $case, $user);
            $this->trace($run, 'tool', $label, $detail, $name);
            $results[] = ['type' => 'tool_result', 'tool_use_id' => $tu['id'], 'content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
                + (isset($result['error']) ? ['is_error' => true] : []);
        }

        if ($final !== null) {
            return $this->finalize($run, $case, $user, $final);
        }

        AgentMessage::create(['agent_run_id' => $run->id, 'seq' => $seq + 1, 'role' => 'user', 'content' => $results]);

        return $run->refresh();
    }

    /**
     * Validate the final answer against the role schema; drop references not in the catalog.
     */
    public function finalize(AgentRun $run, ImagingCase $case, User $user, array $input): AgentRun
    {
        $channel = $this->toolChannel($run);
        $str = fn ($v, $max = 4000) => mb_substr(is_string($v) ? trim($v) : '', 0, $max);
        $list = fn ($v) => array_values(array_slice(array_filter(array_map(fn ($x) => mb_substr(is_string($x) ? trim($x) : '', 0, 400), is_array($v) ? $v : [])), 0, 12));

        // Models occasionally spill tool-call markup or other fields into the answer text: clean it.
        [$cleanAnswer, $spilledSteps] = self::sanitizeAnswer((string) ($input['answer'] ?? ''));
        $input['answer'] = $cleanAnswer;
        if ($spilledSteps && empty($input['nextSteps'])) {
            $input['nextSteps'] = $spilledSteps;
        }

        if ($channel === 'patient') {
            $final = [
                'answer' => $str($input['answer'] ?? '') ?: 'Sorry, I could not answer that. Please ask the staff.',
                'nextSteps' => $list($input['nextSteps'] ?? []),
                'needsStaffAttention' => (bool) ($input['needsStaffAttention'] ?? false),
                'urgent' => (bool) ($input['urgent'] ?? false),
            ];
            if ($final['urgent']) {
                $this->recordUrgent($case, $user, 'Assistant flagged urgent symptoms');
            }
        } else {
            [$refs, $removed] = EvidenceCatalog::verifyReferences(is_array($input['evidenceReferences'] ?? null) ? $input['evidenceReferences'] : []);
            $status = (string) ($input['screeningStatus'] ?? 'NOT_EVALUATED');
            $final = [
                'answer' => $str($input['answer'] ?? '') ?: 'No supported answer.',
                'relevantCaseFacts' => $list($input['relevantCaseFacts'] ?? []),
                'unknowns' => $list($input['unknowns'] ?? []),
                'screeningStatus' => in_array($status, ['SCREENING_COMPLETE', 'INFORMATION_REQUIRED', 'CLINICIAN_REVIEW_REQUIRED', 'OUT_OF_SCOPE', 'URGENT_HANDOFF'], true) ? $status : null,
                'proposedNextStep' => $str($input['proposedNextStep'] ?? '', 600),
                'requiresClinicianReview' => (bool) ($input['requiresClinicianReview'] ?? true),
                'evidenceReferences' => $refs,
                'limitations' => $list($input['limitations'] ?? []),
                'removedReferences' => $removed,
            ];
            if ($removed > 0) {
                $this->trace($run, 'guard', 'Unverified reference removed', $removed.' not in the curated catalog');
            }
        }

        $final['draft'] = $run->final['draft'] ?? null;
        $this->trace($run, 'final', $run->channel === 'escalation_draft' ? 'Drafted escalation for human review' : 'Answer ready');
        $run->refresh();
        $run->update(['status' => 'completed', 'final' => $final]);

        if ($run->channel !== 'escalation_draft') {
            CaseMessage::create([
                'imaging_case_id' => $case->id,
                'channel' => $channel,
                'author' => 'agent',
                'body' => $final['answer'],
                'payload' => $final + ['trace' => $run->trace, 'mode' => $run->mode],
                'agent_run_id' => $run->id,
            ]);
        }

        return $run->refresh();
    }

    /**
     * Strip leaked tool-call markup (e.g. "</answer><parameter name=...>") and raw source ids from an answer.
     *
     * @return array{0: string, 1: list<string>} [clean answer, nextSteps recovered from the spill]
     */
    public static function sanitizeAnswer(string $answer): array
    {
        $steps = [];
        if (preg_match('/<parameter name="nextSteps">\s*(\[.*?\])/s', $answer, $m)) {
            $decoded = json_decode($m[1], true);
            $steps = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
        }
        $cut = preg_split('/<\/?(answer|parameter|invoke|antml|function_calls)/i', $answer, 2);
        $answer = trim($cut[0]);
        // Source ids belong in evidenceReferences, not in prose.
        $answer = preg_replace('/\s*\((?:see\s+)?(?:acr|niddk|radiologyinfo)-[a-z0-9-]+\)/i', '', $answer);

        return [trim($answer), $steps];
    }

    public function urgentHandoff(AgentRun $run, ImagingCase $case, User $user, string $why): AgentRun
    {
        $this->trace($run, 'guard', 'Urgent handoff', $why);
        $this->recordUrgent($case, $user, $why);

        return $this->finalize($run, $case, $user, [
            'answer' => 'What you describe may need urgent attention. Please tell the staff right now, or call your local emergency number / go to the nearest emergency department. Do not wait for a reply here.',
            'nextSteps' => ['Alert the staff now or seek emergency care.'],
            'needsStaffAttention' => true,
            'urgent' => true,
        ]);
    }

    private function recordUrgent(ImagingCase $case, User $user, string $why): void
    {
        $current = $this->facts->current($case->refresh());
        if (($current['urgent_symptoms']->value ?? null) !== 'yes') {
            $this->facts->record($case, $user, FactSource::PatientReported, [['key' => 'urgent_symptoms', 'value' => 'yes', 'note' => $why]], null, 'Patient chat');
        }
    }

    public function abstain(string $channel, string $answer, bool $unstructured = false): array
    {
        if ($channel === 'patient') {
            return ['answer' => $answer, 'nextSteps' => ['Ask the staff at your imaging center.'], 'needsStaffAttention' => true, 'urgent' => false];
        }

        return [
            'answer' => $answer,
            'relevantCaseFacts' => [],
            'unknowns' => [],
            'screeningStatus' => 'NOT_EVALUATED',
            'proposedNextStep' => 'Route to the radiologist.',
            'requiresClinicianReview' => true,
            'evidenceReferences' => [],
            'limitations' => [$unstructured ? 'Unstructured reply — not validated against the response schema.' : 'Assistant abstained.'],
        ];
    }

    public function trace(AgentRun $run, string $type, string $label, ?string $detail = null, ?string $tool = null): void
    {
        $trace = $run->trace ?? [];
        $trace[] = ['seq' => count($trace) + 1, 'type' => $type, 'label' => $label, 'detail' => $detail, 'tool' => $tool];
        $run->trace = $trace;
        $run->save();
    }

    public function state(AgentRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status,
            'mode' => $run->mode,
            'steps' => $run->steps,
            'trace' => $run->trace ?? [],
            'final' => $run->final,
            'error' => $run->status === 'failed' ? 'The assistant could not complete this request.' : null,
        ];
    }

    private function toolChannel(AgentRun $run): string
    {
        return $run->channel === 'escalation_draft' ? 'technologist' : $run->channel;
    }

    private function firstUserText(AgentRun $run): string
    {
        $first = $run->messages()->where('role', 'user')->orderBy('seq')->first();

        return (string) ($first?->content[0]['text'] ?? '');
    }

    private function client(): Client
    {
        return new Client(
            apiKey: (string) config('radcentria.ai.api_key'),
            requestOptions: [
                'transporter' => new LaravelHttpTransport((float) config('radcentria.ai.timeout')),
                'timeout' => (float) config('radcentria.ai.timeout'),
                'maxRetries' => 0, // fail fast; offline mode takes over
            ],
        );
    }
}
