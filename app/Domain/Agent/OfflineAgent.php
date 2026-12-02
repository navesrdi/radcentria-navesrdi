<?php

namespace App\Domain\Agent;

use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Screening\ScreeningStatus;
use App\Domain\Workflow\CaseState;
use App\Models\AgentRun;
use App\Models\CaseFact;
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
        AgentRunner::pinLocale($run); // scripted text in the run's language, whatever the current request's locale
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

        $relevant = array_map(fn ($f) => __($f['item']).': '.($f['value'] ?? '—').($f['unit'] ? " {$f['unit']}" : '').' ('.__($f['provenance']).')', $ctx['facts']);
        $unknowns = array_merge(
            array_map(fn ($f) => __(':item: unknown', ['item' => __($f['item'])]), array_filter($ctx['facts'], fn ($f) => $f['value'] === 'unknown')),
            array_map(fn ($l) => __(':item: not answered', ['item' => __($l)]), $ctx['notAnswered']),
        );
        if (($screen['egfr']['status'] ?? null) !== 'ok' && ($screen['egfr']['status'] ?? null) !== 'not_applicable') {
            $unknowns[] = 'eGFR: '.__($screen['egfr']['status']).($screen['egfr']['reason'] ? ' ('.$screen['egfr']['reason'].')' : '');
        }
        $status = $screen['status'];
        $messages = array_map(fn ($f) => $f['message'], $findings);

        if ($escalationDraft) {
            $reason = __('Safety check blocked: :reason', ['reason' => $messages[0] ?? __('screening requires clinician review')]);
            $question = __('Case').' '.$case->reference.' · '.$case->exam_name.($case->protocol ? ' · '.__('protocol').' '.$case->protocol->code : '')."\n"
                .__('Screening').': '.$status.' ('.implode(' ', array_slice($messages, 0, 3)).")\n"
                .($unknowns ? __('Unknowns').': '.implode('; ', $unknowns)."\n" : '')
                .__('Question: proceed as scheduled, modify the protocol (e.g. a non-contrast alternative), or request more information?');
            $run->update(['final' => ['draft' => ['reason' => mb_substr($reason, 0, 600), 'question' => $question]]]);
            $runner->trace($run, 'tool', 'Drafted escalation (not sent)', null, 'draft_escalation');

            return $runner->finalize($run, $case, $user, [
                'answer' => __('Escalation drafted from the deterministic screening findings. Review and edit it before sending.'),
                'relevantCaseFacts' => $relevant,
                'unknowns' => $unknowns,
                'screeningStatus' => $status,
                'proposedNextStep' => __('Review the draft and send it to the radiologist.'),
                'requiresClinicianReview' => true,
                'evidenceReferences' => $refs,
                'limitations' => [__('Offline demo mode — scripted from rules, not live AI.')],
            ]);
        }

        // Out-of-library / hardware questions: abstain and route.
        if (preg_match(self::HARDWARE_PATTERN, $message)) {
            [, $l3, $d3] = $this->tools->evidence($message, null);
            $runner->trace($run, 'tool', 'Retrieved approved protocol library', 'acquisition parameters site-defined — not provided', 'find_approved_protocol');

            return $runner->finalize($run, $case, $user, [
                'answer' => __('I can\'t answer that: scanner and acquisition parameters are site-defined and not in the approved protocol library or the evidence catalog. Please use your site\'s approved protocol, or ask the radiologist or medical physicist.'),
                'relevantCaseFacts' => $case->protocol ? [__('Assigned protocol').": {$case->protocol->code} — {$case->protocol->name}"] : [],
                'unknowns' => [__('Site-specific acquisition parameters (not provided)')],
                'screeningStatus' => $status,
                'proposedNextStep' => __('Route the technical question to the radiologist or medical physicist.'),
                'requiresClinicianReview' => true,
                'evidenceReferences' => [],
                'limitations' => [__('Abstained: no approved source covers this question.'), __('Offline demo mode — scripted, not live AI.')],
            ]);
        }

        $next = __(match ($status) {
            'CLINICIAN_REVIEW_REQUIRED' => match ($run->role) {
                'technologist' => 'Escalate the exception to the radiologist (the assistant can draft it).',
                'radiologist' => 'Review the findings and sources, then record your decision with a rationale.',
                default => 'Validate patient-reported items and supplement missing information, then route onward.',
            },
            'INFORMATION_REQUIRED' => 'Obtain the missing information before acquisition (missing data is never assumed negative).',
            'URGENT_HANDOFF' => 'Urgent: hand off to staff immediately; not handled by the routine queue.',
            'OUT_OF_SCOPE' => 'Out of scope for this rule set — route to the radiologist.',
            default => 'Proceed with the radiologist-authorized plan. "Screening complete" is not a permission to inject.',
        });
        $answer = __('Screening status: :status.', ['status' => ScreeningStatus::from($status)->label()]).' '.($messages ? implode(' ', array_slice($messages, 0, 4)) : __('No flags among the evaluated rules.'));

        return $runner->finalize($run, $case, $user, [
            'answer' => $answer,
            'relevantCaseFacts' => $relevant,
            'unknowns' => $unknowns,
            'screeningStatus' => $status,
            'proposedNextStep' => $next,
            'requiresClinicianReview' => $status !== 'SCREENING_COMPLETE',
            'evidenceReferences' => $refs,
            'limitations' => [__('Rule set is a DRAFT pending clinical approval.'), __('Offline demo mode — scripted from rules, not live AI.')],
        ]);
    }

    private function patient(AgentRun $run, ImagingCase $case, User $user, string $message, AgentRunner $runner): array
    {
        $current = $this->facts->current($case);
        $questions = FactCatalog::patientQuestionsFor($case);
        $awaiting = CaseFact::where('imaging_case_id', $case->id)->where('status', 'draft')->pluck('key')->all();
        $pending = array_values(array_filter(array_keys($questions), fn ($k) => ! isset($current[$k]) && ! in_array($k, $awaiting, true)));
        $runner->trace($run, 'tool', 'Read pending checklist', count($pending).' unanswered', 'get_pending_screening');

        if ($case->state !== CaseState::Draft) {
            [$ev, $l, $d] = $this->tools->evidence($message.' preparation contrast', 'patient');
            $runner->trace($run, 'tool', $l, $d, 'retrieve_evidence');
            $first = $ev['results'][0] ?? null;

            return [
                // Source titles and excerpts stay in their original language (a quotation, not a translation).
                'answer' => __('Your pre-screening has been submitted and is with your care team (:state).', ['state' => $case->state->label()]).' '
                    .($first ? __('From ":title" (original language):', ['title' => $first['title']]).' '.trim(str_replace(['<<SOURCE_TEXT>>', '<<END_SOURCE_TEXT>>'], '', $first['summary'])) : '')
                    .' '.__('For anything about your own care, please ask the staff.'),
                'nextSteps' => [__('Bring your Imaging Passport to the front desk.'), __('Tell the staff about any change since you answered.')],
                'needsStaffAttention' => false,
                'urgent' => false,
            ];
        }

        $proposals = [];
        $lower = mb_strtolower($message);
        if (! isset($current['prior_contrast_reaction']) && preg_match('/(reaction|hives|allerg|rash|itch|swell|reação|reacao|urticária|urticaria|alergia|coceira|inchaço|reacción|reaccion|ronchas|picazón|hinchazón)/iu', $lower) && ! preg_match('/(\bnever\b|\bno (reaction|allerg)|did ?n[o\']t (have|get)|have ?n[o\']t (had|got)|nunca|não tive|nao tive|no tuve)/iu', $lower)) {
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
        $tri = fn ($v) => __(['yes' => 'Yes', 'no' => 'No', 'unknown' => 'Unknown'][$v] ?? $v);
        $noted = $proposals ? __('Thank you — I noted: :items. Please confirm it in the box above.', ['items' => implode('; ', array_map(fn ($p) => __($questions[$p['key']]['label']).' = '.($questions[$p['key']]['type'] === 'tri' ? $tri($p['value']) : __('your description')), $proposals))]).' ' : '';
        $ask = $remaining
            ? __('Next question: :question', ['question' => __($questions[$remaining[0]]['question'])]).($questions[$remaining[0]]['type'] === 'tri' ? ' '.__('(yes / no / I don\'t know)') : '')
            : __('That covers every question. Please review your answers and press "Submit pre-screening".');
        if (! $proposals && $pending) {
            $noted = __('I didn\'t quite catch that.').' ';
        }

        return [
            'answer' => $noted.$ask,
            'nextSteps' => $proposals ? [__('Confirm or correct what I noted.')] : [],
            'needsStaffAttention' => false,
            'urgent' => false,
        ];
    }

    private function parseTri(string $text): ?string
    {
        return match (true) {
            // English, Portuguese and Spanish answers.
            (bool) preg_match('/(don\'?t know|do not know|not sure|unsure|no idea|can\'?t remember|cannot remember|don\'?t remember|maybe|não sei|nao sei|não lembro|talvez|no sé|no se|no estoy seguro|no estoy segura|no recuerdo|quizás|quizas)/u', $text) => 'unknown',
            (bool) preg_match('/(^|[^\p{L}])(no|nope|never|não|nao|none|nunca|nenhum|ninguno|i don\'?t|i do not)([^\p{L}]|$)/u', $text) => 'no',
            (bool) preg_match('/(^|[^\p{L}])(yes|yeah|yep|sim|sí|si|claro|tenho|tengo|i do|i have|i am|correct|i take|tomo)([^\p{L}]|$)/u', $text) => 'yes',
            default => null,
        };
    }
}
