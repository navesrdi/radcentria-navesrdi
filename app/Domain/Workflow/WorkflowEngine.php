<?php

namespace App\Domain\Workflow;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CaseAccess;
use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Passport\PassportService;
use App\Domain\Protocols\ExamCatalog;
use App\Domain\Safety\UrgencyService;
use App\Domain\Screening\ScreeningEngine;
use App\Enums\Role;
use App\Models\AgentRun;
use App\Models\ClinicianDecision;
use App\Models\Escalation;
use App\Models\ImagingCase;
use App\Models\MriImplant;
use App\Models\Protocol;
use App\Models\User;
use App\Support\Tx;
use Illuminate\Support\Facades\DB;

/**
 * Server-side state machine. Clients send action names, never state strings.
 * Each action runs in a DB transaction with an optimistic version check.
 */
class WorkflowEngine
{
    public function __construct(
        private readonly FactService $facts,
        private readonly ScreeningEngine $screening,
        private readonly ClinicalGuard $clinical,
        private readonly UrgencyService $urgency,
    ) {}

    /**
     * Transition table: action => from states, allowed roles, reason required.
     * Target states are resolved per preset/policy in perform().
     */
    /** Display label of an action for this case's policy (null if unknown). */
    public function actionLabel(ImagingCase $case, string $action): ?string
    {
        return $this->definitions(WorkflowPolicy::for($case))[$action]['label'] ?? null;
    }

    public function definitions(WorkflowPolicy $policy): array
    {
        $S = fn (CaseState ...$s) => array_map(fn ($x) => $x->value, $s);
        $protocolActor = $policy->protocolActor()->value;

        return [
            'submit_intake' => ['label' => __('Submit pre-screening'), 'from' => $S(CaseState::Draft), 'roles' => ['patient'], 'reason' => false],
            'start_nursing_review' => ['label' => __('Start nursing review'), 'from' => $S(CaseState::IntakeSubmitted), 'roles' => ['nurse'], 'reason' => false],
            'complete_nursing_review' => ['label' => __('Complete nursing validation & route onward'), 'from' => $S(CaseState::NursingReview), 'roles' => ['nurse'], 'reason' => false],
            'information_supplied' => ['label' => __('Information supplied — return for review'), 'from' => $S(CaseState::InformationRequired), 'roles' => ['nurse'], 'reason' => false],
            'select_protocol' => [
                'label' => $protocolActor === 'radiologist' ? 'Assign protocol (radiologist)' : 'Select standing protocol',
                'from' => $S(CaseState::ProtocolReview), 'roles' => [$protocolActor], 'reason' => $protocolActor === 'radiologist',
            ],
            'confirm_safety_check' => ['label' => __('Confirm safety check'), 'from' => $S(CaseState::ProtocolAssigned), 'roles' => ['technologist'], 'reason' => false],
            'escalate' => [
                'label' => __('Escalate exception to radiologist'),
                'from' => $S(CaseState::ProtocolReview, CaseState::ProtocolAssigned, CaseState::ReadyForAcquisition, CaseState::Hold),
                'roles' => ['technologist'], 'reason' => true,
            ],
            // Physician-first: the radiologist can resolve an exception directly at protocol review (explicit decision).
            'record_decision' => [
                'label' => __('Record decision (simulated)'),
                'from' => $protocolActor === 'radiologist' ? $S(CaseState::Escalated, CaseState::Hold, CaseState::ProtocolReview) : $S(CaseState::Escalated, CaseState::Hold),
                'roles' => ['radiologist'], 'reason' => true,
            ],
            // MRI: refer open implant/device questions to the MR safety team (radiologist acting as MR safety reviewer).
            'refer_mr_safety' => [
                'label' => __('Refer to the MR safety team'),
                'from' => $S(CaseState::NursingReview, CaseState::ProtocolReview, CaseState::ProtocolAssigned, CaseState::InformationRequired, CaseState::Hold),
                'roles' => ['nurse', 'technologist'], 'reason' => true, 'mrOnly' => true,
            ],
            'acknowledge_decision' => ['label' => __('Acknowledge returned decision'), 'from' => $S(CaseState::DecisionRecorded), 'roles' => ['technologist'], 'reason' => false],
            'record_acquisition' => ['label' => __('Record acquisition (simulated)'), 'from' => $S(CaseState::ReadyForAcquisition), 'roles' => ['technologist'], 'reason' => false],
            'close_case' => ['label' => __('Close case'), 'from' => $S(CaseState::AcquisitionComplete), 'roles' => ['technologist'], 'reason' => false],
            // Not a state change: authorized staff document their assessment of an urgent alert. Offered only while one is
            // active — in EVERY state, including a cancelled or closed case: cancelling the exam never resolves an urgent
            // condition, and the alert must stay actionable (the case is not reopened by resolving it).
            'resolve_urgent_alert' => [
                'label' => __('Resolve urgent alert after assessment'),
                'from' => array_values(array_map(fn ($x) => $x->value, CaseState::cases())),
                'roles' => $policy->urgentResolverRoles(), 'reason' => true, 'onlyWhenUrgent' => true,
            ],
        ];
    }

    /**
     * Actions this user may attempt now, with guard status (blocked reason or null).
     *
     * @return list<array{name:string,label:string,reasonRequired:bool,blockedReason:?string}>
     */
    public function availableActions(ImagingCase $case, User $user): array
    {
        if (! CaseAccess::canView($user, $case)) {
            return [];
        }
        $policy = WorkflowPolicy::for($case);
        $out = [];
        foreach ($this->definitions($policy) as $name => $def) {
            if (! in_array($case->state->value, $def['from'], true) || ! in_array($user->role->value, $def['roles'], true)) {
                continue;
            }
            if (($def['onlyWhenUrgent'] ?? false) && ! $this->urgency->isActive($case)) {
                continue;
            }
            if (($def['mrOnly'] ?? false) && $case->modality !== 'MR') {
                continue;
            }
            $out[] = [
                'name' => $name,
                'label' => $def['label'],
                'reasonRequired' => $def['reason'],
                'blockedReason' => $this->guard($case, $name, $policy, []),
            ];
        }

        return $out;
    }

    public function perform(ImagingCase $case, string $action, User $user, array $input, int $expectedVersion): ImagingCase
    {
        return Tx::run(function () use ($case, $action, $user, $input, $expectedVersion) {
            $case->refresh();
            abort_unless(CaseAccess::canView($user, $case), 403);

            if ($case->version !== $expectedVersion) {
                throw WorkflowException::stale();
            }

            $policy = WorkflowPolicy::for($case);
            $def = $this->definitions($policy)[$action] ?? null;
            if (! $def) {
                throw new WorkflowException(__('Unknown action.'));
            }
            if (! in_array($user->role->value, $def['roles'], true)) {
                abort(403);
            }
            if (! in_array($case->state->value, $def['from'], true)) {
                throw new WorkflowException(__('This action is not available in the current step (:step).', ['step' => $case->state->label()]));
            }
            $reason = trim((string) ($input['reason'] ?? ''));
            if ($def['reason'] && $reason === '') {
                throw new WorkflowException(__('A reason / rationale is required.'));
            }
            if ($blocked = $this->guard($case, $action, $policy, $input)) {
                throw new WorkflowException($blocked);
            }

            $from = $case->state;
            $to = $this->execute($case, $action, $user, $input, $policy, $reason);

            $affected = ImagingCase::where('id', $case->id)->where('version', $case->version)
                ->update(['state' => $to->value, 'version' => $case->version + 1, 'updated_at' => now()]);
            if ($affected !== 1) {
                throw WorkflowException::stale();
            }
            $case->refresh();

            AuditLogger::record("workflow.{$action}", $user, $case, ['state'], $from->value, $to->value);
            $this->screening->evaluateAndStore($case);

            if ($action === 'submit_intake') {
                app(PassportService::class)->issue($case, $user);
            }

            return $case;
        });
    }

    /** Guards: returns a human-readable reason when blocked, otherwise null. Clinical checks go through ClinicalGuard. */
    public function guard(ImagingCase $case, string $action, WorkflowPolicy $policy, array $input): ?string
    {
        switch ($action) {
            case 'submit_intake':
                // Never blocked by urgency: submitting gets the information to the care team sooner.
                $current = $this->facts->current($case);
                $missing = array_filter(FactCatalog::requiredKeysFor($case), fn ($k) => ! isset($current[$k]));
                if ($missing) {
                    return __('Please answer every question (choose "I don\'t know" if unsure): :items.', ['items' => implode(', ', array_map(fn ($k) => __(FactCatalog::get($k)['label']), $missing))]);
                }

                return null;

            case 'complete_nursing_review':
            case 'information_supplied':
                if ($blocked = $this->clinical->urgentBlocker($case)) {
                    return $blocked;
                }
                $current = $this->facts->current($case);
                $unverified = collect($current)
                    ->filter(fn ($f) => FactCatalog::isSafety($f->key) && $f->source_type->value === 'patient_reported')
                    ->keys()->all();
                if ($policy->nursingRequired() && $unverified) {
                    return __('Validate each patient-reported safety item first (confirm or correct): :items.', ['items' => implode(', ', array_map(fn ($k) => __(FactCatalog::get($k)['label']), $unverified))]);
                }

                return null;

            case 'select_protocol':
                if ($blocked = $this->clinical->urgentBlocker($case)) {
                    return $blocked;
                }
                // Physician-first: a routine assignment must not stand in for an exception decision.
                if ($policy->protocolActor() === Role::Radiologist) {
                    // Per-finding check: any unresolved finding (even under a favorable aggregate) needs a decision.
                    if ($this->clinical->unresolvedFindings($case) !== []) {
                        return __('Screening shows a clinical exception: use "Record decision" (approve or modify protocol, with a rationale) instead of a routine assignment.');
                    }
                }
                if ($input === []) {
                    return null; // availability check only (no submission)
                }
                if (empty($input['protocol_id'])) {
                    return __('Choose a protocol from this institution\'s library.');
                }

                return $this->protocolGuard($case, $input['protocol_id'] ?? null, standing: $policy->protocolActor() === Role::Technologist, allowContrastChange: false);

            case 'confirm_safety_check':
            case 'record_acquisition':
                $blockers = $this->clinical->progressionBlockers($case);

                return $blockers ? implode(' ', $blockers) : null;

            case 'record_decision':
                if ($input === []) {
                    return null; // availability check only (no submission)
                }
                $decision = DecisionType::tryFrom((string) ($input['decision'] ?? ''));
                if (! $decision || $decision === DecisionType::AssignProtocol) {
                    return __('Choose a valid decision.');
                }
                if ($decision->resolvesException() && ($blocked = $this->clinical->urgentBlocker($case))) {
                    return $blocked;
                }
                // R03: every blocking finding a decision would resolve must be reviewed EXPLICITLY (one tick each);
                // nothing is marked as reviewed on the radiologist's behalf.
                if ($decision->resolvesException()) {
                    $required = $this->clinical->reviewableFindingIds($case);
                    $given = array_values(array_unique(array_filter((array) ($input['reviewed_findings'] ?? []), 'is_string')));
                    if ($unknown = array_diff($given, $required)) {
                        return __('These items are not open findings of this case (reload the case): :items.', ['items' => implode(', ', $unknown)]);
                    }
                    if ($missing = array_diff($required, $given)) {
                        return __('Review each blocking finding explicitly before deciding. Not yet reviewed: :items.', ['items' => implode(', ', $missing)]);
                    }
                }
                if ($decision === DecisionType::ModifyProtocol) {
                    return $this->protocolGuard($case, $input['protocol_id'] ?? null, standing: false, allowContrastChange: true);
                }
                if ($decision === DecisionType::Approve) {
                    $protocolId = ! empty($input['protocol_id']) ? $input['protocol_id'] : $case->protocol_id;
                    if (! $protocolId) {
                        return __('Select the protocol being approved.');
                    }

                    return $this->protocolGuard($case, $protocolId, standing: false, allowContrastChange: false);
                }

                return null;

            case 'acknowledge_decision':
                $d = $case->decisions()->latest('id')->first();
                if (! $d || $d->is_stale || ! $d->decision->resolvesException()) {
                    return __('No valid (non-stale) radiologist decision to acknowledge.');
                }
                $blockers = $this->clinical->progressionBlockers($case);

                return $blockers ? implode(' ', $blockers) : null;

            case 'close_case':
                return $this->clinical->urgentBlocker($case);

            case 'refer_mr_safety':
                if ($case->modality !== 'MR') {
                    return __('The MRI Safety Navigator applies to MR orders only.');
                }

                return collect($this->clinical->unresolvedFindings($case))->contains(fn ($f) => str_starts_with($f['ruleId'], 'mri.'))
                    ? null : __('No open MR safety item to refer.');

            case 'resolve_urgent_alert':
                if (! $this->urgency->isActive($case)) {
                    return __('There is no active urgent alert.');
                }
                // Resolution preserves the assessment: an open alert must have a documented in-person assessment first.
                $open = $this->urgency->openAlert($case);

                return $open && ! $open->hasAssessment() ? __('Document the in-person assessment and the action taken before resolving the alert.') : null;
        }

        return null;
    }

    private function protocolGuard(ImagingCase $case, mixed $protocolId, bool $standing, bool $allowContrastChange): ?string
    {
        $p = $protocolId ? Protocol::where('id', (int) $protocolId)->where('institution_id', $case->institution_id)->first() : null;
        if (! $p) {
            return __('Choose a protocol from this institution\'s library.');
        }
        if (! $p->isActive()) {
            return __('This protocol is not active/approved.');
        }
        if ($reason = ExamCatalog::incompatibility($case, $p, $allowContrastChange)) {
            return $reason;
        }
        if ($standing && ! $p->standing_eligible) {
            return __('This protocol is not eligible for standing-order selection.');
        }

        return null;
    }

    private function execute(ImagingCase $case, string $action, User $user, array $input, WorkflowPolicy $policy, string $reason): CaseState
    {
        switch ($action) {
            case 'submit_intake':
                $case->forceFill(['intake_submitted_at' => now()])->saveQuietly();

                return $policy->nursingRequired() ? CaseState::IntakeSubmitted : CaseState::ProtocolReview;

            case 'start_nursing_review':
                return CaseState::NursingReview;

            case 'complete_nursing_review':
                return CaseState::ProtocolReview;

            case 'information_supplied':
                $esc = $case->escalations()->where('status', 'INFO_REQUESTED')->latest('id')->first();
                if ($esc) {
                    $esc->update(['status' => 'OPEN']);

                    return CaseState::Escalated;
                }

                return CaseState::ProtocolReview;

            case 'select_protocol':
                $case->forceFill(['protocol_id' => (int) $input['protocol_id']])->saveQuietly();
                if ($policy->protocolActor() === Role::Radiologist) {
                    ClinicianDecision::create([
                        'imaging_case_id' => $case->id,
                        'case_version' => $case->version,
                        'decision' => DecisionType::AssignProtocol,
                        'rationale' => $reason,
                        'protocol_id' => (int) $input['protocol_id'],
                        'evidence_ids' => EvidenceCatalog::filterIds($input['evidence_ids'] ?? []),
                        'reviewer_id' => $user->id,
                    ] + $this->decisionBinding($case));
                }

                return CaseState::ProtocolAssigned;

            case 'confirm_safety_check':
                return CaseState::ReadyForAcquisition;

            case 'escalate':
                $snapshot = $this->snapshot($case);
                Escalation::create([
                    'imaging_case_id' => $case->id,
                    'created_by' => $user->id,
                    'assignee_role' => 'radiologist',
                    'assigned_to' => $case->assigned_radiologist_id,
                    'reason' => $reason,
                    'question' => trim((string) ($input['question'] ?? '')) ?: $reason,
                    'snapshot' => $snapshot + ['agentProvenance' => $this->agentProvenance($case, $input['agent_run_id'] ?? null)],
                    // Only a run of THIS case can be linked (provenance must never point at another case's run).
                    'agent_run_id' => $this->agentProvenance($case, $input['agent_run_id'] ?? null)['runId'] ?? null,
                    'status' => 'OPEN',
                    'case_version' => $case->version,
                ]);

                return CaseState::Escalated;

            case 'record_decision':
                $decision = DecisionType::from($input['decision']);
                $esc = $case->escalations()->whereIn('status', ['OPEN'])->latest('id')->first();
                $protocolId = ! empty($input['protocol_id']) ? (int) $input['protocol_id'] : $case->protocol_id;

                ClinicianDecision::create([
                    'imaging_case_id' => $case->id,
                    'escalation_id' => $esc?->id,
                    'case_version' => $case->version,
                    'decision' => $decision,
                    'rationale' => $reason,
                    'protocol_id' => in_array($decision, [DecisionType::Approve, DecisionType::ModifyProtocol], true) ? $protocolId : null,
                    'evidence_ids' => EvidenceCatalog::filterIds($input['evidence_ids'] ?? []),
                    'reviewer_id' => $user->id,
                ] + $this->decisionBinding($case, $decision->resolvesException() ? (array) ($input['reviewed_findings'] ?? []) : []));

                if (in_array($decision, [DecisionType::Approve, DecisionType::ModifyProtocol], true) && $protocolId) {
                    $case->forceFill(['protocol_id' => $protocolId])->saveQuietly();
                }

                $esc?->update(['status' => $decision === DecisionType::RequestInformation ? 'INFO_REQUESTED' : 'ANSWERED']);

                return match ($decision) {
                    DecisionType::Approve, DecisionType::ModifyProtocol => CaseState::DecisionRecorded,
                    DecisionType::RequestInformation => CaseState::InformationRequired,
                    DecisionType::Decline => CaseState::Canceled,
                };

            case 'refer_mr_safety':
                Escalation::create([
                    'imaging_case_id' => $case->id,
                    'created_by' => $user->id,
                    'assignee_role' => 'radiologist',
                    'kind' => 'mr_safety',
                    'assigned_to' => $case->assigned_radiologist_id,
                    'reason' => $reason,
                    'question' => trim((string) ($input['question'] ?? '')) ?: $reason,
                    'snapshot' => $this->snapshot($case) + ['implants' => MriImplant::where('imaging_case_id', $case->id)->where('status', 'active')->get()->toArray()],
                    'status' => 'OPEN',
                    'case_version' => $case->version,
                ]);

                return CaseState::Escalated;

            case 'acknowledge_decision':
                return CaseState::ReadyForAcquisition;

            case 'record_acquisition':
                if ($note = trim((string) ($input['note'] ?? ''))) {
                    $this->facts->record($case, $user, FactSource::StaffConfirmed, [[
                        'key' => 'staff_note', 'value' => 'Simulated acquisition: '.$note,
                    ]], $case->version);
                    $case->refresh();
                }

                return CaseState::AcquisitionComplete;

            case 'close_case':
                return CaseState::Complete;

            case 'resolve_urgent_alert':
                $this->urgency->resolve($case, $user, $reason);

                return $case->refresh()->state;
        }

        throw new WorkflowException(__('Unknown action.'));
    }

    /**
     * What a decision is bound to: the findings the radiologist reviewed now (each by rule id), the safety-fact
     * fingerprint and the pinned policy version. Any later change makes the decision stop covering those findings.
     */
    public function decisionBinding(ImagingCase $case, ?array $reviewed = null): array
    {
        $open = $this->clinical->reviewableFindingIds($case);

        return [
            // Only what the radiologist explicitly ticked (R03); a routine assignment records nothing as reviewed.
            'reviewed_findings' => array_values(array_intersect($open, array_filter((array) $reviewed, 'is_string'))),
            'facts_fingerprint' => ClinicalGuard::factsFingerprint($case),
            'policy_version' => (int) $case->policy_version,
        ];
    }

    /** Provenance of an assistant draft attached to a handoff: origin, model (if live), audit run id, versions. */
    private function agentProvenance(ImagingCase $case, mixed $runId): ?array
    {
        $run = $runId ? AgentRun::where('id', (int) $runId)->where('imaging_case_id', $case->id)->first() : null;
        if (! $run) {
            return null;
        }
        $meta = $run->final['meta'] ?? [];

        return [
            'runId' => $run->id,
            'kind' => $meta['kind'] ?? ($run->mode === 'live' ? 'live_ai' : 'offline_scripted'),
            'model' => ($meta['kind'] ?? null) === 'live_ai' ? $run->model : null,
            'validated' => (bool) ($meta['validated'] ?? false),
            'locale' => $run->locale,
            'rulesetVersion' => $run->ruleset_version,
            'policyVersion' => $run->policy_version,
            'humanReviewed' => true, // the sender reviewed and sent it; the assistant never sends
        ];
    }

    /** Snapshot of the case for an escalation: facts (with provenance), screening, protocol. */
    public function snapshot(ImagingCase $case): array
    {
        $current = $this->facts->current($case);
        $screen = $this->screening->evaluate($case);

        return [
            'caseVersion' => $case->version,
            'state' => $case->state->value,
            'protocol' => $case->protocol?->only(['id', 'code', 'name']),
            'facts' => collect($current)->map(fn ($f) => [
                'key' => $f->key,
                'label' => FactCatalog::get($f->key)['label'] ?? $f->key,
                'value' => $f->value,
                'unit' => $f->unit,
                'source' => $f->source_type->value,
            ])->values()->all(),
            'screening' => ['status' => $screen['status']->value, 'findings' => $screen['findings'], 'egfr' => $screen['egfr']],
        ];
    }
}
