<?php

namespace App\Domain\Workflow;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CaseAccess;
use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Passport\PassportService;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Screening\ScreeningStatus;
use App\Enums\Role;
use App\Models\ClinicianDecision;
use App\Models\Escalation;
use App\Models\ImagingCase;
use App\Models\Protocol;
use App\Models\User;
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
    ) {}

    /**
     * Transition table: action => from states, allowed roles, reason required.
     * Target states are resolved per preset/policy in perform().
     */
    public function definitions(WorkflowPolicy $policy): array
    {
        $S = fn (CaseState ...$s) => array_map(fn ($x) => $x->value, $s);
        $protocolActor = $policy->protocolActor()->value;

        return [
            'submit_intake' => ['label' => 'Submit pre-screening', 'from' => $S(CaseState::Draft), 'roles' => ['patient'], 'reason' => false],
            'start_nursing_review' => ['label' => 'Start nursing review', 'from' => $S(CaseState::IntakeSubmitted), 'roles' => ['nurse'], 'reason' => false],
            'complete_nursing_review' => ['label' => 'Complete nursing validation & route onward', 'from' => $S(CaseState::NursingReview), 'roles' => ['nurse'], 'reason' => false],
            'information_supplied' => ['label' => 'Information supplied — return for review', 'from' => $S(CaseState::InformationRequired), 'roles' => ['nurse'], 'reason' => false],
            'select_protocol' => [
                'label' => $protocolActor === 'radiologist' ? 'Assign protocol (radiologist)' : 'Select standing protocol',
                'from' => $S(CaseState::ProtocolReview), 'roles' => [$protocolActor], 'reason' => $protocolActor === 'radiologist',
            ],
            'confirm_safety_check' => ['label' => 'Confirm safety check', 'from' => $S(CaseState::ProtocolAssigned), 'roles' => ['technologist'], 'reason' => false],
            'escalate' => [
                'label' => 'Escalate exception to radiologist',
                'from' => $S(CaseState::ProtocolReview, CaseState::ProtocolAssigned, CaseState::ReadyForAcquisition, CaseState::Hold),
                'roles' => ['technologist'], 'reason' => true,
            ],
            'record_decision' => ['label' => 'Record decision (simulated)', 'from' => $S(CaseState::Escalated, CaseState::Hold), 'roles' => ['radiologist'], 'reason' => true],
            'acknowledge_decision' => ['label' => 'Acknowledge returned decision', 'from' => $S(CaseState::DecisionRecorded), 'roles' => ['technologist'], 'reason' => false],
            'record_acquisition' => ['label' => 'Record acquisition (simulated)', 'from' => $S(CaseState::ReadyForAcquisition), 'roles' => ['technologist'], 'reason' => false],
            'close_case' => ['label' => 'Close case', 'from' => $S(CaseState::AcquisitionComplete), 'roles' => ['technologist'], 'reason' => false],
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
            // Protocol selection in the standing preset is offered only while the case can be protocolled.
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
        return DB::transaction(function () use ($case, $action, $user, $input, $expectedVersion) {
            $case->refresh();
            abort_unless(CaseAccess::canView($user, $case), 403);

            if ($case->version !== $expectedVersion) {
                throw WorkflowException::stale();
            }

            $policy = WorkflowPolicy::for($case);
            $def = $this->definitions($policy)[$action] ?? null;
            if (! $def) {
                throw new WorkflowException('Unknown action.');
            }
            if (! in_array($user->role->value, $def['roles'], true)) {
                abort(403);
            }
            if (! in_array($case->state->value, $def['from'], true)) {
                throw new WorkflowException('This action is not available in the current step ('.$case->state->label().').');
            }
            $reason = trim((string) ($input['reason'] ?? ''));
            if ($def['reason'] && $reason === '') {
                throw new WorkflowException('A reason / rationale is required.');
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

    /** Guards: returns a human-readable reason when blocked, otherwise null. */
    public function guard(ImagingCase $case, string $action, WorkflowPolicy $policy, array $input): ?string
    {
        switch ($action) {
            case 'submit_intake':
                $current = $this->facts->current($case);
                $missing = array_filter(FactCatalog::requiredKeys($case->patient), fn ($k) => ! isset($current[$k]));
                if ($missing) {
                    return 'Please answer every question (choose "I don\'t know" if unsure): '
                        .implode(', ', array_map(fn ($k) => FactCatalog::get($k)['label'], $missing)).'.';
                }

                return null;

            case 'complete_nursing_review':
            case 'information_supplied':
                $current = $this->facts->current($case);
                $unverified = collect($current)
                    ->filter(fn ($f) => FactCatalog::isSafety($f->key) && $f->source_type->value === 'patient_reported')
                    ->keys()->all();
                if ($policy->nursingRequired() && $unverified) {
                    return 'Validate each patient-reported safety item first (confirm or correct): '
                        .implode(', ', array_map(fn ($k) => FactCatalog::get($k)['label'], $unverified)).'.';
                }

                return null;

            case 'select_protocol':
                if (! array_key_exists('protocol_id', $input)) {
                    return null; // availability check only
                }

                return $this->protocolGuard($case, $input['protocol_id'] ?? null, $policy, standing: $policy->protocolActor() === Role::Technologist);

            case 'confirm_safety_check':
                if (! $case->protocol_id || ! Protocol::where('id', $case->protocol_id)->where('institution_id', $case->institution_id)->where('status', 'APPROVED')->exists()) {
                    return 'An active approved protocol is required.';
                }
                $result = $this->screening->evaluate($case);
                $status = $result['status'];
                if (in_array($status, [ScreeningStatus::UrgentHandoff, ScreeningStatus::OutOfScope], true)) {
                    return 'Screening status is '.$status->value.' — escalate; acquisition cannot proceed from the routine path.';
                }
                $validDecision = $this->validPermittingDecision($case);
                if ($status === ScreeningStatus::InformationRequired && ! $validDecision) {
                    return 'Information is still required (missing data is never assumed negative). Escalate or have nursing supplement it.';
                }
                if ($policy->requiresPhysicianReview($result['findings']) && ! $validDecision) {
                    return 'Screening flags require radiologist review before acquisition. Escalate the exception.';
                }

                return null;

            case 'record_decision':
                if (! array_key_exists('decision', $input)) {
                    return null;
                }
                $decision = DecisionType::tryFrom((string) $input['decision']);
                if (! $decision || $decision === DecisionType::AssignProtocol) {
                    return 'Choose a valid decision.';
                }
                if ($decision === DecisionType::ModifyProtocol) {
                    return $this->protocolGuard($case, $input['protocol_id'] ?? null, $policy, standing: false);
                }
                if ($decision === DecisionType::Approve && ! $case->protocol_id && empty($input['protocol_id'])) {
                    return 'Select the protocol being approved.';
                }
                if ($decision === DecisionType::Approve && ! empty($input['protocol_id'])) {
                    return $this->protocolGuard($case, $input['protocol_id'], $policy, standing: false);
                }

                return null;

            case 'acknowledge_decision':
                $d = $case->decisions()->latest('id')->first();
                if (! $d || $d->is_stale || ! $d->decision->permitsAcquisition()) {
                    return 'No valid (non-stale) radiologist decision to acknowledge.';
                }

                return null;
        }

        return null;
    }

    private function protocolGuard(ImagingCase $case, mixed $protocolId, WorkflowPolicy $policy, bool $standing): ?string
    {
        $p = $protocolId ? Protocol::where('id', (int) $protocolId)->where('institution_id', $case->institution_id)->first() : null;
        if (! $p) {
            return 'Choose a protocol from this institution\'s library.';
        }
        if (! $p->isActive()) {
            return 'This protocol is not active/approved.';
        }
        if ($p->modality !== $case->modality) {
            return 'Protocol modality does not match the ordered exam.';
        }
        if ($standing && ! $p->standing_eligible) {
            return 'This protocol is not eligible for standing-order selection.';
        }

        return null;
    }

    private function validPermittingDecision(ImagingCase $case): ?ClinicianDecision
    {
        $d = $case->decisions()->latest('id')->first();

        return $d && ! $d->is_stale && $d->decision->permitsAcquisition() ? $d : null;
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
                    ]);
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
                    'snapshot' => $snapshot,
                    'agent_run_id' => $input['agent_run_id'] ?? null,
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
                ]);

                if (in_array($decision, [DecisionType::Approve, DecisionType::ModifyProtocol], true) && $protocolId) {
                    $case->forceFill(['protocol_id' => $protocolId])->saveQuietly();
                }

                $esc?->update(['status' => $decision === DecisionType::RequestInformation ? 'INFO_REQUESTED' : 'ANSWERED']);

                return match ($decision) {
                    DecisionType::Approve, DecisionType::ModifyProtocol => CaseState::DecisionRecorded,
                    DecisionType::RequestInformation => CaseState::InformationRequired,
                    DecisionType::Decline => CaseState::Canceled,
                };

            case 'acknowledge_decision':
                return CaseState::ReadyForAcquisition;

            case 'record_acquisition':
                if ($note = trim((string) ($input['note'] ?? ''))) {
                    $this->facts->record($case, $user, \App\Domain\Cases\FactSource::StaffConfirmed, [[
                        'key' => 'staff_note', 'value' => 'Simulated acquisition: '.$note,
                    ]], $case->version);
                    $case->refresh();
                }

                return CaseState::AcquisitionComplete;

            case 'close_case':
                return CaseState::Complete;
        }

        throw new WorkflowException('Unknown action.');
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
