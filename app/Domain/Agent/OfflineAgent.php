<?php

namespace App\Domain\Agent;

use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Workflow\CaseState;
use App\Models\AgentRun;
use App\Models\ImagingCase;
use App\Models\User;

/**
 * Offline demo mode — scripted, not live AI. Used when no API key is configured, a budget cap is hit,
 * or the API fails. It runs the same real tools (so the trace and data are genuine) and composes
 * template answers. Always labeled in the UI.
 */
class OfflineAgent
{
    public const HARDWARE_PATTERN = '/\b(kvp|kv|mas|pitch|mgy|ctdi|dlp|injection rate|flow rate|ml\/s|scanner|siemens|philips|canon|toshiba|reconstruction|kernel|slice thickness|collimation|dose modulation)\b/i';

    public function __construct(private readonly AgentTools $tools, private readonly FactService $facts) {}

    public function run(AgentRun $run, ImagingCase $case, User $user, string $message, bool $escalationDraft): AgentRun
    {
        $runner = app(AgentRunner::class);
        $run->update(['mode' => 'offline']);

        if ($run->channel === 'patient') {
            return $runner->finalize($run, $case, $user, $this->patient($run, $case, $user, $message, $runner));
        }

        // Professional: same tools a live run would use.
        [$ctx, $l1, $d1] = $this->tools->caseContext($case, 'technologist');
        $runner->trace($run, 'tool', $l1, $d1, 'get_case_context');
        [$screen, $l2, $d2] = $this->tools->evaluate($case);
        $runner->trace($run, 'tool', $l2, $d2, 'evaluate_screening', AgentRunner::retrievedSources('evaluate_screening', $screen));

        $findings = $screen['findings'];
        $sourceIds = [];
        foreach ($findings as $f) {
            foreach ($f['sources'] as $s) {
                $sourceIds[$s['sourceId']] = $s['section'];
            }
        }
        $refs = array_map(fn ($id, $section) => ['sourceId' => $id, 'section' => $section], array_keys($sourceIds), $sourceIds);
        if ($refs) {
            $runner->trace($run, 'tool', 'Retrieved evidence', implode(', ', array_keys($sourceIds)), 'retrieve_evidence', $sourceIds);
        }

        $relevant = array_map(fn ($f) => "{$f['item']}: ".($f['value'] ?? '—').($f['unit'] ? " {$f['unit']}" : '')." ({$f['provenance']})", $ctx['facts']);
        $unknowns = array_merge(
            array_map(fn ($f) => "{$f['item']}: unknown", array_filter($ctx['facts'], fn ($f) => $f['value'] === 'unknown')),
            array_map(fn ($l) => "{$l}: not answered", $ctx['notAnswered']),
        );
        if (($screen['egfr']['status'] ?? null) !== 'ok' && ($screen['egfr']['status'] ?? null) !== 'not_applicable') {
            $unknowns[] = 'eGFR: '.$screen['egfr']['status'].($screen['egfr']['reason'] ? ' ('.$screen['egfr']['reason'].')' : '');
        }
        $status = $screen['status'];
        $messages = array_map(fn ($f) => $f['message'], $findings);

        if ($escalationDraft) {
            $reason = 'Safety check blocked: '.($messages[0] ?? 'screening requires clinician review');
            $question = "Case {$case->reference} · {$case->exam_name}".($case->protocol ? " · protocol {$case->protocol->code}" : '')."\n"
                .'Screening: '.$status.' ('.implode(' ', array_slice($messages, 0, 3)).")\n"
                .($unknowns ? 'Unknowns: '.implode('; ', $unknowns)."\n" : '')
                .'Question: proceed as scheduled, modify the protocol (e.g. a non-contrast alternative), or request more information?';
            $run->update(['final' => ['draft' => ['reason' => mb_substr($reason, 0, 600), 'question' => $question]]]);
            $runner->trace($run, 'tool', 'Drafted escalation (not sent)', null, 'draft_escalation');

            return $runner->finalize($run, $case, $user, [
                'answer' => 'Escalation drafted from the deterministic screening findings. Review and edit it before sending.',
                'relevantCaseFacts' => $relevant,
                'unknowns' => $unknowns,
                'screeningStatus' => $status,
                'proposedNextStep' => 'Review the draft and send it to the radiologist.',
                'requiresClinicianReview' => true,
                'evidenceReferences' => $refs,
                'limitations' => ['Offline demo mode — scripted from rules, not live AI.'],
            ]);
        }

        // Out-of-library / hardware questions: abstain and route.
        if (preg_match(self::HARDWARE_PATTERN, $message)) {
            [, $l3, $d3] = $this->tools->evidence($message, null);
            $runner->trace($run, 'tool', 'Retrieved approved protocol library', 'acquisition parameters site-defined — not provided', 'find_approved_protocol');

            return $runner->finalize($run, $case, $user, [
                'answer' => 'I can\'t answer that: scanner and acquisition parameters are site-defined and not in the approved protocol library or the evidence catalog. Please use your site\'s approved protocol, or ask the radiologist or medical physicist.',
                'relevantCaseFacts' => $case->protocol ? ["Assigned protocol: {$case->protocol->code} — {$case->protocol->name}"] : [],
                'unknowns' => ['Site-specific acquisition parameters (not provided)'],
                'screeningStatus' => $status,
                'proposedNextStep' => 'Route the technical question to the radiologist or medical physicist.',
                'requiresClinicianReview' => true,
                'evidenceReferences' => [],
                'limitations' => ['Abstained: no approved source covers this question.', 'Offline demo mode — scripted, not live AI.'],
            ]);
        }

        $next = match ($status) {
            'CLINICIAN_REVIEW_REQUIRED' => match ($run->role) {
                'technologist' => 'Escalate the exception to the radiologist (the assistant can draft it).',
                'radiologist' => 'Review the findings and sources, then record your decision with a rationale.',
                default => 'Validate patient-reported items and supplement missing information, then route onward.',
            },
            'INFORMATION_REQUIRED' => 'Obtain the missing information before acquisition (missing data is never assumed negative).',
            'URGENT_HANDOFF' => 'Urgent: hand off to staff immediately; not handled by the routine queue.',
            'OUT_OF_SCOPE' => 'Out of scope for this rule set — route to the radiologist.',
            default => 'Proceed per the workflow preset. "Screening complete" is not a permission to inject.',
        };
        $answer = 'Screening status: '.str_replace('_', ' ', strtolower($status)).'. '.($messages ? implode(' ', array_slice($messages, 0, 4)) : 'No flags among the evaluated rules.');

        return $runner->finalize($run, $case, $user, [
            'answer' => $answer,
            'relevantCaseFacts' => $relevant,
            'unknowns' => $unknowns,
            'screeningStatus' => $status,
            'proposedNextStep' => $next,
            'requiresClinicianReview' => $status !== 'SCREENING_COMPLETE',
            'evidenceReferences' => $refs,
            'limitations' => ['Rule set is a DRAFT pending clinical approval.', 'Offline demo mode — scripted from rules, not live AI.'],
        ]);
    }

    private function patient(AgentRun $run, ImagingCase $case, User $user, string $message, AgentRunner $runner): array
    {
        $current = $this->facts->current($case);
        $questions = FactCatalog::patientQuestions($case->patient);
        $awaiting = \App\Models\CaseFact::where('imaging_case_id', $case->id)->where('status', 'draft')->pluck('key')->all();
        $pending = array_values(array_filter(array_keys($questions), fn ($k) => ! isset($current[$k]) && ! in_array($k, $awaiting, true)));
        $runner->trace($run, 'tool', 'Read pending checklist', count($pending).' unanswered', 'get_pending_screening');

        if ($case->state !== CaseState::Draft) {
            [$ev, $l, $d] = $this->tools->evidence($message.' preparation contrast', 'patient');
            $runner->trace($run, 'tool', $l, $d, 'retrieve_evidence');
            $first = $ev['results'][0] ?? null;

            return [
                'answer' => 'Your pre-screening has been submitted and is with your care team ('.$case->state->label().'). '
                    .($first ? 'From "'.$first['title'].'": '.trim(str_replace(['<<SOURCE_TEXT>>', '<<END_SOURCE_TEXT>>'], '', $first['summary'])) : '')
                    .' For anything about your own care, please ask the staff.',
                'nextSteps' => ['Bring your Imaging Passport to the front desk.', 'Tell the staff about any change since you answered.'],
                'needsStaffAttention' => false,
                'urgent' => false,
            ];
        }

        $proposals = [];
        $lower = mb_strtolower($message);
        if (! isset($current['prior_contrast_reaction']) && preg_match('/(reaction|hives|allerg|rash|itch|swell)/i', $lower) && ! preg_match('/(\bnever\b|\bno (reaction|allerg)|did ?n[o\']t (have|get)|have ?n[o\']t (had|got))/i', $lower)) {
            $proposals[] = ['key' => 'prior_contrast_reaction', 'value' => 'yes'];
            $proposals[] = ['key' => 'prior_reaction_details', 'value' => mb_substr($message, 0, 500)];
        } elseif ($pending) {
            $key = $pending[0];
            $value = $questions[$key]['type'] === 'tri' ? $this->parseTri($lower) : (mb_strlen(trim($message)) > 2 ? mb_substr($message, 0, 500) : null);
            if ($value !== null) {
                $proposals[] = ['key' => $key, 'value' => $value];
            }
        }

        if ($proposals) {
            [, $l, $d] = $this->tools->execute('propose_intake_updates', ['items' => $proposals], $run, $case, $user);
            $runner->trace($run, 'tool', $l, $d, 'propose_intake_updates');
        }

        $proposedKeys = array_column($proposals, 'key');
        $remaining = array_values(array_filter($pending, fn ($k) => ! in_array($k, $proposedKeys, true)));
        $noted = $proposals ? 'Thank you — I noted: '.implode('; ', array_map(fn ($p) => $questions[$p['key']]['label'].' = '.($questions[$p['key']]['type'] === 'tri' ? $p['value'] : 'your description'), $proposals)).'. Please confirm it below. ' : '';
        $ask = $remaining
            ? 'Next question: '.$questions[$remaining[0]]['question'].($questions[$remaining[0]]['type'] === 'tri' ? ' (yes / no / I don\'t know)' : '')
            : 'That covers every question. Please review your answers and press "Submit pre-screening".';
        if (! $proposals && $pending) {
            $noted = 'I didn\'t quite catch that. ';
        }

        return [
            'answer' => $noted.$ask,
            'nextSteps' => $proposals ? ['Confirm or correct what I noted.'] : [],
            'needsStaffAttention' => false,
            'urgent' => false,
        ];
    }

    private function parseTri(string $text): ?string
    {
        return match (true) {
            (bool) preg_match('/(don\'?t know|do not know|not sure|unsure|no idea|can\'?t remember|cannot remember|don\'?t remember|maybe|não sei|nao sei)/u', $text) => 'unknown',
            (bool) preg_match('/\b(no|nope|never|não|nao|none|i don\'?t|i do not)\b/u', $text) => 'no',
            (bool) preg_match('/\b(yes|yeah|yep|sim|i do|i have|i am|correct|i take)\b/u', $text) => 'yes',
            default => null,
        };
    }
}
