<?php

namespace App\Domain\Safety;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Workflow\WorkflowException;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Models\CareTask;
use App\Models\ImagingCase;
use App\Models\UrgentAlert;
use App\Models\UrgentAlertEvent;
use App\Models\User;
use App\Support\Tx;

/**
 * Explicit urgency. Raising works without the chat, the AI or any message quota. An open alert blocks
 * workflow progression (ClinicalGuard) until authorized staff resolve it with a documented note.
 * The absence of an alert is never treated as proof that the patient is safe.
 */
class UrgencyService
{
    public const RESOLVER_ROLES = [Role::Nurse, Role::Radiologist];

    /**
     * Deterministic phrases describing possibly urgent symptoms, in English, Portuguese and Spanish: the same
     * safety rule applies in every supported language.
     */
    public const SYMPTOM_PATTERN = '/(can\'?t breathe|cannot breathe|no longer breathe|unable to breathe|trouble breathing|difficulty breathing|hard to breathe|short(ness)? of breath|chest pain|throat (is )?(swelling|closing|tight)|swollen (throat|lips|tongue|face)|(lips|tongue|face) (is |are )?swelling|faint(ed|ing)?|passing out|passed out|anaphyla'
        // Portuguese
        .'|falta de ar|dificuldade (para|de|pra) respirar|custando a respirar|dif[íi]cil respirar|n[ãa]o consigo respirar|n[ãa]o consigo mais respirar|dor no peito|garganta (est[áa] )?(fechando|inchada|inchando|apertada)|(l[áa]bios?|l[íi]ngua|rosto|cara) (est[áa]o? )?inchad[oa]s?|(l[áa]bios?|l[íi]ngua|rosto) inchando|desmai(ei|ando|ar|o)|anafila'
        // Spanish
        .'|falta de aire|me falta el aire|dificultad para respirar|(me )?cuesta respirar|no puedo respirar|dolor (en el|de|del) pecho|garganta (se (me )?est[áa] )?(cerr[áa]ndo(se)?|hinchada|apretada)|(labios|lengua|cara) hinchad[oa]s?|se me (hinchan|hincha) (los labios|la lengua|la cara|la garganta)|me (desmay[ée]|estoy desmayando)|desmayo|anafila)/iu';

    /** Clear markers that the symptom happened in the past (e.g. describing a prior contrast reaction). */
    private const PAST_PATTERN = '/\b(ago|last (year|month|week|time)|years? back|in (19|20)\d\d|when i was|used to|previous(ly)?|prior (scan|ct|reaction|exam)|history of|back in|once|the last time'
        .'|há \d+ anos|ha \d+ anos|anos atrás|no passado|ano passado|da última vez|da ultima vez|uma vez|anteriormente|quando eu era|em (19|20)\d\d'
        .'|hace \d+ años|hace años|años atrás|en el pasado|el año pasado|la última vez|la ultima vez|una vez|cuando era|en (19|20)\d\d)\b/iu';

    /** Markers that the symptom is happening now. */
    private const PRESENT_PATTERN = '/\b(now|right now|currently|today|at the moment|this morning|tonight|just started|i\'?m having|i am having|i have|i feel|i\'?m feeling|is happening'
        .'|agora|neste momento|nesse momento|hoje|estou com|estou sentindo|estou tendo|est[áa] acontecendo|come[çc]ou agora'
        .'|ahora|en este momento|hoy|estoy con|estoy sintiendo|me siento|tengo|est[áa] pasando|acaba de empezar)\b/iu';

    /** The symptom happened but is over (resolved / went away), in EN, PT and ES. */
    private const RESOLVED_PATTERN = '/(*UCP)\b(went away|has gone|is gone|it\'s gone|resolved|passou|já passou|melhorou|não sinto mais|não tenho mais|se me pasó|ya pasó|desapareció|se fue)\b/iu';

    /** A negation right before the symptom words, in the same sentence. */
    private const NEGATION_BEFORE = '/\b(no|not|never|without|denies|deny|don\'?t have|do not have|doesn\'?t have|no more|n[ãa]o (tenho|tem|estou com|sinto|h[áa])|nenhuma?|sem|nega|sin|no (tengo|tiene|siento|hay)|niega|ning[úu]n(a)?)\b[^.!?]{0,25}$/iu';

    /** A question about a hypothetical situation (what to do IF …), not a report of what is happening. */
    private const HYPOTHETICAL_PATTERN = '/\b(what if|if i|if you|in case|should i|what (should|do) i do if|e se|se eu|caso eu|o que (fa[çc]o|devo fazer) se|y si|si (tengo|me|siento)|qu[ée] hago si|en caso de)\b/iu';

    public function __construct(private readonly FactService $facts) {}

    /**
     * Classify a patient chat message: 'current' (raise an alert), 'past' (a history, no alert), or null.
     * Ambiguous phrasing (symptom words, no clear past marker) counts as current: missing a real emergency is worse.
     */
    public static function classify(string $text): ?string
    {
        // EVERY red-flag mention is read in its own clause (not only the first one in a sentence): "no chest pain but
        // I can't breathe now" is current; "I had trouble breathing last year, it went away" is past; "what if I
        // faint?" is hypothetical; "não tenho falta de ar" is negated. Anything not clearly negated, resolved, past or
        // hypothetical stays cautious (current): missing a real emergency is worse. No AI involved.
        $signals = [];
        foreach (preg_split('/(?<=[.!?;\n])\s+/u', $text) ?: [$text] as $sentence) {
            if (! preg_match_all(self::SYMPTOM_PATTERN, $sentence, $mm, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            $sentencePresent = (bool) preg_match(self::PRESENT_PATTERN, $sentence);
            $sentencePast = (bool) preg_match(self::PAST_PATTERN, $sentence);
            foreach ($mm[0] as [$mention, $offset]) {
                $signals[] = self::classifyMention($sentence, (int) $offset, $sentencePresent, $sentencePast);
            }
        }
        foreach (['current', 'past', 'hypothetical'] as $s) {
            if (in_array($s, $signals, true)) {
                return $s === 'hypothetical' ? null : $s;
            }
        }

        return null;
    }

    /** One mention, judged within its clause (split at commas, semicolons and contrast words in EN/PT/ES). */
    private static function classifyMention(string $sentence, int $offset, bool $sentencePresent, bool $sentencePast): string
    {
        $boundary = '/(,|;|\s-\s|\b(but|however|although|though|whereas|and now|mas|porém|porem|contudo|embora|e agora|pero|sin embargo|aunque|y ahora)\b)/iu';
        $before = substr($sentence, 0, $offset);
        $after = substr($sentence, $offset);
        $startParts = preg_split($boundary, $before) ?: [$before];
        $clauseBefore = (string) end($startParts);
        $clauseAfter = (string) (preg_split($boundary, $after, 2)[0] ?? $after);
        $clause = $clauseBefore.$clauseAfter;

        if (preg_match(self::NEGATION_BEFORE, mb_substr($clauseBefore, -40))) {
            return 'negated';
        }
        // "…but it went away" / "…, já passou": the resolution may follow in the next clause (until another symptom).
        $rest = (string) (preg_split(self::SYMPTOM_PATTERN, substr($after, 1), 2)[0] ?? $after);
        if (preg_match(self::RESOLVED_PATTERN, $clause) || preg_match(self::RESOLVED_PATTERN, $rest)) {
            return 'past';
        }
        $strongPresent = (bool) preg_match('/(*UCP)\b(right now|now|currently|at the moment|agora|neste momento|nesse momento|ahora|en este momento)\b/iu', $clause);
        if (! $strongPresent && preg_match(self::HYPOTHETICAL_PATTERN, $clause)) {
            return 'hypothetical';
        }
        if (preg_match(self::PRESENT_PATTERN, $clause)) {
            return 'current';
        }
        if (preg_match(self::PAST_PATTERN, $clause)) {
            return 'past';
        }

        // No marker in the clause: fall back to the sentence, cautiously.
        return $sentencePresent || ! $sentencePast ? 'current' : 'past';
    }

    public function openAlert(ImagingCase $case): ?UrgentAlert
    {
        return $case->urgentAlerts()->where('status', 'OPEN')->latest('id')->first();
    }

    /** Raise (or re-confirm) an urgent alert. Idempotent while one is open. */
    /**
     * Symptoms reported after the case was closed (Sprint 5, 3.5): a post-exam task for the care team, with an
     * owner role, a queue, a status and a mandatory human resolution. The closed case itself is never changed.
     * Idempotent while one task of this kind is open.
     */
    public function raisePostExam(ImagingCase $case, ?User $by, string $source, ?string $note = null): CareTask
    {
        return Tx::run(function () use ($case, $by, $source, $note) {
            $open = CareTask::where('imaging_case_id', $case->id)->where('kind', 'post_exam_symptoms')->where('status', 'OPEN')->first();
            if ($open) {
                return $open;
            }
            $task = CareTask::create([
                'imaging_case_id' => $case->id,
                'institution_id' => $case->institution_id,
                'sandbox_key' => $case->sandbox_key,
                'kind' => 'post_exam_symptoms',
                'source' => $source,
                'note' => $note ? mb_substr($note, 0, 500) : null,
                'assignee_role' => 'nurse',
                'assigned_to' => $case->assigned_nurse_id,
                'created_by' => $by?->id,
            ]);
            AuditLogger::record('care_task.created', $by, $case, [$source]);

            return $task;
        });
    }

    public function raise(ImagingCase $case, ?User $by, string $source, ?string $note = null): UrgentAlert|CareTask
    {
        if ($case->refresh()->state->isTerminal()) {
            return $this->raisePostExam($case, $by, $source, $note);
        }

        return Tx::run(function () use ($case, $by, $source, $note) {
            $case->refresh();
            $alert = $this->openAlert($case);
            if (! $alert) {
                $alert = UrgentAlert::create([
                    'imaging_case_id' => $case->id,
                    'raised_by' => $by?->id,
                    'source' => $source,
                    'note' => $note ? mb_substr($note, 0, 500) : null,
                    'status' => 'OPEN',
                ]);
                AuditLogger::record('urgent.raised', $by, $case, [$source]);
                $this->event($alert, $by, 'raised', $note ? mb_substr($note, 0, 500) : null, null, $case->version);
            }
            // The safety fact keeps decisions honest (stale + HOLD); closed cases keep their record unchanged.
            $current = $this->facts->current($case);
            if (! $case->state->isTerminal() && ($current['urgent_symptoms']->value ?? null) !== 'yes') {
                $this->facts->record($case, $by,
                    $by?->role === Role::Patient ? FactSource::PatientReported : FactSource::StaffConfirmed,
                    [['key' => 'urgent_symptoms', 'value' => 'yes', 'note' => $alert->sourceLabel()]], null,
                    $source === 'patient_button' ? 'Patient urgent button' : ($source === 'staff' ? 'Staff' : 'Patient chat'));
            }

            return $alert->refresh();
        });
    }

    /**
     * Resolve every open alert after a staff assessment. Called inside the workflow engine's transaction
     * (action resolve_urgent_alert), so it is versioned and audited like any transition.
     */
    public function resolve(ImagingCase $case, User $by, string $resolution): void
    {
        abort_unless(in_array($by->role->value, WorkflowPolicy::for($case)->urgentResolverRoles(), true), 403);
        foreach ($case->urgentAlerts()->where('status', 'OPEN')->get() as $alert) {
            $alert->update([
                'status' => 'RESOLVED', 'stage' => 'resolved', 'resolved_by' => $by->id, 'resolver_role' => $by->role->value,
                'resolution' => mb_substr($resolution, 0, 1000), 'resolved_at' => now(),
            ]);
            $this->event($alert, $by, 'resolved', mb_substr($resolution, 0, 1000), null, $case->version);
        }
        $current = $this->facts->current($case);
        // A closed or cancelled case keeps its fact record unchanged; the alert itself carries the resolution.
        if (! $case->state->isTerminal() && ($current['urgent_symptoms']->value ?? null) === 'yes') {
            $this->facts->record($case, $by, FactSource::StaffConfirmed, [[
                'key' => 'urgent_symptoms', 'value' => 'no',
                'note' => 'Urgent concern assessed and resolved by '.$by->role->label().': '.mb_substr($resolution, 0, 300),
            ]], $case->version, 'Recorded by '.$by->role->label());
            $case->refresh();
        }
    }

    /**
     * Lifecycle steps before resolution. None of them resolves the alert or changes the clinical state: each one is
     * versioned (optimistic check + version bump so other screens see the change), audited and kept as an event.
     */
    public function acknowledge(ImagingCase $case, User $by, int $alertId, int $version): UrgentAlert
    {
        return $this->step($case, $by, $alertId, $version, ['nurse', 'technologist', 'radiologist'], function (UrgentAlert $a) use ($by, $case) {
            if ($a->stage !== 'registered') {
                throw new WorkflowException(__('This alert was already acknowledged.'));
            }
            $a->update(['stage' => 'acknowledged']);
            $this->event($a, $by, 'acknowledged', null, null, $case->version);
        }, 'urgent.acknowledged');
    }

    public function assess(ImagingCase $case, User $by, int $alertId, int $version, string $assessment, string $actionTaken): UrgentAlert
    {
        if (trim($assessment) === '' || trim($actionTaken) === '') {
            throw new WorkflowException(__('Document both the in-person assessment and the action taken.'));
        }

        return $this->step($case, $by, $alertId, $version, ['nurse', 'radiologist'], function (UrgentAlert $a) use ($by, $case, $assessment, $actionTaken) {
            if (in_array($a->stage, ['registered', 'acknowledged'], true)) {
                $a->update(['stage' => 'in_assessment']);
            }
            $this->event($a, $by, 'assessment', mb_substr(trim($assessment), 0, 1000), mb_substr(trim($actionTaken), 0, 1000), $case->version);
        }, 'urgent.assessment_recorded');
    }

    public function refer(ImagingCase $case, User $by, int $alertId, int $version, string $question): UrgentAlert
    {
        if (trim($question) === '') {
            throw new WorkflowException(__('Write what the physician should review.'));
        }

        return $this->step($case, $by, $alertId, $version, ['nurse', 'technologist'], function (UrgentAlert $a) use ($by, $case, $question) {
            $a->update(['stage' => 'referred']);
            $this->event($a, $by, 'referred', mb_substr(trim($question), 0, 1000), null, $case->version);
        }, 'urgent.referred');
    }

    private function step(ImagingCase $case, User $by, int $alertId, int $version, array $roles, \Closure $fn, string $audit): UrgentAlert
    {
        abort_unless(in_array($by->role->value, $roles, true), 403);

        return Tx::run(function () use ($case, $by, $alertId, $version, $fn, $audit) {
            $case->refresh();
            if ($case->version !== $version) {
                throw WorkflowException::stale();
            }
            $alert = $case->urgentAlerts()->where('id', $alertId)->first();
            abort_unless($alert, 404);
            if ($alert->status !== 'OPEN') {
                throw new WorkflowException(__('This alert is already resolved. A new alert can be raised if symptoms recur.'));
            }
            $fn($alert);
            $affected = ImagingCase::where('id', $case->id)->where('version', $version)->update(['version' => $version + 1, 'updated_at' => now()]);
            if ($affected !== 1) {
                throw WorkflowException::stale();
            }
            AuditLogger::record($audit, $by, $case->refresh(), ['urgent_alert']);

            return $alert->refresh();
        });
    }

    private function event(UrgentAlert $alert, ?User $by, string $kind, ?string $note, ?string $actionTaken, ?int $caseVersion): void
    {
        UrgentAlertEvent::create([
            'urgent_alert_id' => $alert->id, 'imaging_case_id' => $alert->imaging_case_id, 'user_id' => $by?->id,
            'role' => $by?->role?->value, 'kind' => $kind, 'note' => $note, 'action_taken' => $actionTaken, 'case_version' => $caseVersion,
        ]);
    }

    /** True while an alert is open or the current urgent-symptoms fact says yes. */
    public function isActive(ImagingCase $case): bool
    {
        if ($case->urgentAlerts()->where('status', 'OPEN')->exists()) {
            return true;
        }
        if ($case->state->isTerminal()) {
            return false; // a closed case's facts are frozen: only an open alert keeps it active
        }

        return ($this->facts->current($case)['urgent_symptoms']->value ?? null) === 'yes';
    }
}
