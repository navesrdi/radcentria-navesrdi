<?php

namespace App\Domain\Cases;

use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Facility\FacilityGuide;
use App\Domain\Protocols\ExamCatalog;
use App\Domain\Safety\UrgencyService;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\WorkflowEngine;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\AuditEvent;
use App\Models\CareTask;
use App\Models\CaseFact;
use App\Models\EvidenceSource;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\PatientQuestion;
use App\Models\Protocol;
use App\Models\ReportVersion;
use App\Models\User;

/**
 * Builds role-appropriate view models. Patients never receive staff notes, internal rules or decision UI.
 */
class CasePresenter
{
    public function __construct(
        private readonly FactService $facts,
        private readonly ScreeningEngine $screening,
        private readonly WorkflowEngine $engine,
        private readonly UrgencyService $urgency,
        private readonly ClinicalGuard $clinical,
    ) {}

    public function header(ImagingCase $case): array
    {
        $case->loadMissing('patient', 'institution', 'protocol');

        return [
            'id' => $case->id,
            'reference' => $case->reference,
            'examName' => __($case->exam_name),
            'examCode' => $case->exam_code,
            'modality' => $case->modality,
            'contrast' => $case->contrast,
            'bodyRegion' => ExamCatalog::regionFor($case),
            'indication' => $case->clinical_indication ? __($case->clinical_indication) : null,
            'scheduledAt' => $case->scheduled_at?->toIso8601String(),
            'state' => $case->state->value,
            'stateLabel' => $case->state->label(),
            'stateTone' => $case->state->tone(),
            'version' => $case->version,
            'preset' => $case->preset->value,
            'presetLabel' => $case->preset->label(),
            'institution' => $case->institution->name,
            'isSandbox' => $case->is_sandbox,
            'scenario' => $case->scenario,
            'patient' => [
                'name' => $case->patient->name,
                'age' => $case->patient->ageOn(),
                'ageLabel' => $case->patient->ageLabel(),
                'birthDatePrecision' => $case->patient->birth_date_precision ?? 'day',
                'sex' => $case->patient->sex,
                'administrativeGender' => $case->patient->administrative_gender,
                'mrn' => $case->patient->mrn,
                'synthetic' => $case->patient->is_synthetic,
                'external' => $case->patient->external_source,
            ],
            'protocol' => $case->protocol ? $this->protocol($case->protocol) : null,
            'updatedAt' => $case->updated_at?->toIso8601String(),
        ];
    }

    public function protocol(Protocol $p): array
    {
        return [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'modality' => $p->modality,
            'bodyRegion' => $p->body_region, 'contrast' => $p->contrast, 'indications' => $p->indications,
            'notes' => $p->notes, 'status' => $p->status, 'standingEligible' => $p->standing_eligible, 'synthetic' => $p->is_synthetic,
        ];
    }

    public function fact(CaseFact $f): array
    {
        $def = FactCatalog::get($f->key);

        return [
            'id' => $f->id,
            'key' => $f->key,
            'label' => __($def['label'] ?? $f->key),
            'value' => ($def['type'] ?? null) === 'lab' && is_numeric($f->value) ? (string) round((float) $f->value, 2) : $f->value,
            'unit' => $f->unit,
            'enteredValue' => $f->entered_value,
            'enteredUnit' => $f->entered_unit,
            'observedOn' => $f->observed_on?->toDateString(),
            'source' => $f->source_type->value,
            'sourceLabel' => $f->source_type->label(),
            'sourceDetail' => $f->source_detail,
            'author' => $f->author ? ['name' => $f->author->name, 'role' => $f->author->role->label()] : null,
            'note' => $f->note,
            'supersedesId' => $f->supersedes_id,
            'status' => $f->status,
            'caseVersion' => $f->case_version,
            'createdAt' => $f->created_at?->toIso8601String(),
        ];
    }

    /** Staff view: every checklist item with current value, history and provenance. */
    public function staffFacts(ImagingCase $case): array
    {
        $all = CaseFact::with('author')->where('imaging_case_id', $case->id)->orderBy('id')->get();
        $current = $this->facts->current($case);
        $out = [];
        foreach (FactCatalog::all() as $key => $def) {
            $history = $all->where('key', $key)->where('status', 'active')->values();
            $out[] = [
                'key' => $key,
                'label' => __($def['label']),
                'group' => __($def['group']),
                'type' => $def['type'],
                'options' => $def['options'] ?? null,
                'unit' => $def['unit'] ?? null,
                'safety' => $def['safety'],
                'required' => in_array($key, FactCatalog::requiredKeysFor($case), true),
                'current' => isset($current[$key]) ? $this->fact($current[$key]) : null,
                'history' => $history->map(fn ($f) => $this->fact($f))->all(),
            ];
        }

        return $out;
    }

    public function screening(ImagingCase $case): array
    {
        $r = $this->screening->evaluate($case);
        $set = ScreeningEngine::describe();

        return [
            'status' => $r['status']->value,
            'statusLabel' => $r['status']->label(),
            'findings' => $r['findings'],
            'rulesetTitle' => __($set['title']),
            'egfr' => $r['egfr'],
            'ruleset' => ['id' => $set['id'], 'version' => $set['version'], 'status' => $set['status'], 'title' => $set['title']],
        ];
    }

    public function staffView(ImagingCase $case, User $user): array
    {
        $case->loadMissing('patient', 'institution', 'protocol');
        $policy = WorkflowPolicy::for($case);
        $screening = $this->screening($case);

        $sourceIds = collect($screening['findings'])->flatMap(fn ($f) => array_column($f['sources'], 'sourceId'))->unique()->values();
        // Lazy (closures): the case page's background poll excludes these rarely-changing, heavy props, so they are
        // not even computed then. A full visit (and every action, which redirects back) still sends them.
        $evidence = fn () => EvidenceSource::where('audience', 'professional')->orderBy('id')->get()
            ->map(fn ($s) => EvidenceCatalog::card($s) + ['relevant' => $sourceIds->contains($s->id)])
            ->sortByDesc('relevant')->values();

        $decisions = $case->decisions()->with('reviewer', 'protocol')->orderBy('id')->get()->map(fn ($d) => [
            'id' => $d->id,
            'decision' => $d->decision->value,
            'decisionLabel' => $d->decision->label(),
            'rationale' => $d->rationale,
            'protocol' => $d->protocol ? ['code' => $d->protocol->code, 'name' => $d->protocol->name] : null,
            'evidenceIds' => $d->evidence_ids ?? [],
            'reviewer' => $d->reviewer->name,
            'caseVersion' => $d->case_version,
            'isStale' => $d->is_stale,
            'staleReason' => $d->stale_reason,
            'createdAt' => $d->created_at?->toIso8601String(),
        ]);

        $escalations = $case->escalations()->with('creator')->orderBy('id')->get()->map(fn ($e) => [
            'id' => $e->id,
            'reason' => $e->reason,
            'question' => $e->question,
            'status' => $e->status,
            'createdBy' => $e->creator->name,
            'caseVersion' => $e->case_version,
            'snapshot' => $e->snapshot,
            'agentRunId' => $e->agent_run_id,
            'createdAt' => $e->created_at?->toIso8601String(),
        ]);

        $passport = $case->qrTokens()->latest('id')->first();

        $alerts = $case->urgentAlerts()->with('raiser', 'resolver', 'events.user')->latest('id')->limit(5)->get();
        $resolverRoles = $policy->urgentResolverRoles();
        $roleV = $user->role->value;

        return [
            'case' => $this->header($case),
            'care' => $this->careTimeline($case),
            'urgent' => [
                'active' => $this->urgency->isActive($case),
                // Institution policy: who may resolve. Each step is permission-checked again on the server.
                'resolverRoles' => $resolverRoles,
                'can' => [
                    'acknowledge' => in_array($roleV, ['nurse', 'technologist', 'radiologist'], true),
                    'assess' => in_array($roleV, ['nurse', 'radiologist'], true),
                    'refer' => in_array($roleV, ['nurse', 'technologist'], true),
                    'resolve' => in_array($roleV, $resolverRoles, true),
                ],
                'alerts' => $alerts->map(fn ($a) => [
                    'id' => $a->id, 'status' => $a->status, 'stage' => $a->stage ?? ($a->status === 'OPEN' ? 'registered' : 'resolved'),
                    'source' => $a->source, 'sourceLabel' => $a->sourceLabel(), 'note' => $a->note,
                    'raisedBy' => $a->raiser?->name, 'raisedAt' => $a->created_at?->toIso8601String(),
                    'resolvedBy' => $a->resolver?->name, 'resolverRole' => $a->resolver_role ? Role::from($a->resolver_role)->label() : null,
                    'resolution' => $a->resolution, 'resolvedAt' => $a->resolved_at?->toIso8601String(),
                    'hasAssessment' => $a->events->contains('kind', 'assessment'),
                    'events' => $a->events->map(fn ($e) => [
                        'id' => $e->id, 'kind' => $e->kind, 'note' => $e->note, 'actionTaken' => $e->action_taken,
                        'by' => $e->user?->name, 'role' => $e->role ? Role::from($e->role)->label() : null, 'at' => $e->created_at?->toIso8601String(),
                    ])->values(),
                ])->values(),
            ],
            // Deterministic blockers on the path to acquisition (rules engine + workflow guard, never the AI).
            // Shown from protocol review onward (before that, nursing is still collecting the information).
            'blockers' => in_array($case->state, [CaseState::ProtocolReview, CaseState::ProtocolAssigned, CaseState::Escalated, CaseState::DecisionRecorded,
                CaseState::ReadyForAcquisition, CaseState::Hold, CaseState::InformationRequired, CaseState::AcquisitionComplete], true)
                ? $this->clinical->progressionBlockers($case) : [],
            'policy' => $policy->toArray(),
            // "My Questions" the patient left for the care team (answers are a professional's, never Marie's).
            'patientQuestions' => PatientQuestion::with('answerer')->where('imaging_case_id', $case->id)->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->orderByDesc('id')->get()->map->present()->values(),
            // Orders linked to this case (the requisition behind the exam), with any change waiting for review.
            'orders' => ImagingOrder::where('imaging_case_id', $case->id)->latest('id')->get()->map(fn ($o) => [
                'id' => $o->id, 'reference' => $o->reference, 'status' => $o->status, 'version' => $o->version, 'source' => $o->source,
                'rawText' => $o->raw_text, 'reviewRequired' => $o->case_review_required, 'reviewReason' => $o->case_review_reason,
                'proposalStatus' => $o->proposal['status'] ?? null, 'baseProtocol' => $o->proposal['base']['code'] ?? null,
            ])->values(),
            'readiness' => app(ClinicalReadiness::class)->for($case),
            // R03: the findings a radiologist decision must review one by one (key + message), never pre-ticked.
            'reviewable' => collect(app(ScreeningEngine::class)->evaluate($case)['findings'])
                ->filter(fn ($f) => in_array($f['key'] ?? $f['ruleId'], $this->clinical->reviewableFindingIds($case), true))
                ->map(fn ($f) => ['key' => $f['key'] ?? $f['ruleId'], 'ruleId' => $f['ruleId'], 'message' => $f['message']])->values()->all(),
            'actions' => $this->engine->availableActions($case, $user),
            'facts' => $this->staffFacts($case),
            'drafts' => CaseFact::where('imaging_case_id', $case->id)->where('status', 'draft')->get()->map(fn ($f) => $this->fact($f)),
            'screening' => $screening,
            'evidence' => $evidence,
            'protocols' => fn () => Protocol::where('institution_id', $case->institution_id)->orderBy('code')->get()->map(fn ($p) => $this->protocol($p)),
            'escalations' => $escalations,
            'decisions' => $decisions,
            'changesSinceIntake' => $this->changesSinceIntake($case),
            'timeline' => $this->timeline($case),
            'messages' => fn () => $case->messages()->where('channel', $user->role->value)->orderBy('id')->get()
                ->map(fn ($m) => ['id' => $m->id, 'author' => $m->author, 'body' => $m->body, 'payload' => $m->payload, 'agentRunId' => $m->agent_run_id, 'createdAt' => $m->created_at?->toIso8601String()]),
            'passport' => $passport ? [
                'issuedAt' => $passport->created_at?->toIso8601String(),
                'redeemedAt' => $passport->redeemed_at?->toIso8601String(),
                'expired' => $passport->expires_at->isPast(),
                'revoked' => (bool) $passport->revoked_at,
            ] : null,
        ];
    }

    /** Facts added or changed by anyone other than the patient after intake submission. */
    public function changesSinceIntake(ImagingCase $case): array
    {
        if (! $case->intake_submitted_at) {
            return [];
        }

        return CaseFact::with('author', 'supersedes')
            ->where('imaging_case_id', $case->id)
            ->where('status', 'active')
            ->where('created_at', '>=', $case->intake_submitted_at)
            ->where('source_type', '!=', 'patient_reported')
            ->orderBy('id')->get()
            ->map(function ($f) {
                $prev = $f->supersedes;
                $prevFact = $prev ? $this->fact($prev) : null;
                $cur = $this->fact($f);

                return $cur + [
                    'previousValue' => $prevFact['value'] ?? null,
                    'previousSource' => $prev?->source_type?->label(),
                    'previousObservedOn' => $prevFact['observedOn'] ?? null,
                    'previousEntered' => $prev?->entered_unit ? trim($prev->entered_value.' '.$prev->entered_unit) : null,
                    // What exactly changed — value, collection date, entry unit, provenance — so nothing is silent.
                    'changes' => $prev ? array_values(array_filter([
                        $prevFact['value'] !== $cur['value'] ? 'value' : null,
                        $prevFact['observedOn'] !== $cur['observedOn'] ? 'date' : null,
                        ($prev->entered_unit ?? null) !== ($f->entered_unit ?? null) ? 'unit' : null,
                        $prev->source_type !== $f->source_type ? 'provenance' : null,
                    ])) : ['new'],
                    'changed' => $prev ? $prevFact['value'] !== $cur['value'] : true,
                ];
            })->all();
    }

    public function timeline(ImagingCase $case): array
    {
        return AuditEvent::with('actor')->where('imaging_case_id', $case->id)->orderBy('id')->get()->map(fn ($e) => [
            'id' => $e->id,
            'type' => $e->event_type,
            'label' => self::eventLabel($e->event_type),
            'actor' => $e->actor?->name ?? __('System'),
            'role' => $e->actor_role,
            'fields' => $e->changed_fields ?? [],
            'from' => $e->from_state,
            'to' => $e->to_state,
            'toLabel' => $e->to_state && CaseState::tryFrom($e->to_state) ? CaseState::from($e->to_state)->label() : $e->to_state,
            'version' => $e->case_version,
            'at' => $e->created_at?->toIso8601String(),
        ])->all();
    }

    public static function eventLabel(string $type): string
    {
        return [
            'facts.recorded' => __('Facts recorded'),
            'facts.proposed' => __('Assistant proposed answers (awaiting confirmation)'),
            'decision.marked_stale' => __('Decision marked stale (new safety information)'),
            'workflow.hold' => __('Case placed on hold for re-review'),
            'passport.issued' => __('Imaging Passport issued'),
            'passport.revoked' => __('Imaging Passport revoked'),
            'passport.redeemed' => __('Imaging Passport redeemed by staff'),
            'passport.redeem_denied' => __('Passport redemption denied'),
            'agent.run' => __('AI assistant run'),
            'fhir.imported' => __('Imported from SIIM FHIR'),
            'urgent.raised' => __('Urgent alert raised'),
            'urgent.acknowledged' => __('Urgent alert acknowledged'),
            'urgent.assessment_recorded' => __('Urgent alert: in-person assessment recorded'),
            'urgent.referred' => __('Urgent alert: physician review requested'),
            'workflow.resolve_urgent_alert' => __('Urgent alert resolved by staff after assessment'),
            'demo.sandbox_created' => __('Sandbox case created'),
            'report.preliminary' => __('Preliminary report saved'),
            'report.final' => __('Report signed (simulated)'),
            'report.amended' => __('Report amended (new version; original preserved)'),
            'report.released' => __('Report released to the patient portal'),
            'aftersign.extracted' => __('Draft recommendations extracted for review'),
            'aftersign.item_created' => __('Follow-up item added manually'),
            'aftersign.approved' => __('Follow-up communication approved by clinician'),
            'aftersign.rejected' => __('Follow-up item rejected by clinician'),
            'aftersign.communicated' => __('Follow-up communicated (in-platform)'),
            'aftersign.physician_acknowledged' => __('Referring physician acknowledged (simulated demo inbox)'),
            'aftersign.patient_acknowledged' => __('Patient acknowledged'),
            'aftersign.resolved' => __('Follow-up resolved'),
            'policy.applied' => __('New institution policy version applied'),
            'care_task.created' => __('Post-exam task created'),
            'care_task.resolved' => __('Post-exam task resolved'),
            'mri.implant_added' => __('MRI: implant record added'),
            'mri.implant_revised' => __('MRI: implant record revised'),
            'mri.implant_removed' => __('MRI: implant record removed'),
            'mri.implant_verified' => __('MRI: implant verified by the MR safety reviewer'),
            'workflow.submit_intake' => __('Pre-screening submitted'),
            'workflow.start_nursing_review' => __('Nursing review started'),
            'workflow.complete_nursing_review' => __('Nursing review completed'),
            'workflow.information_supplied' => __('Information supplied'),
            'workflow.select_protocol' => __('Protocol selected'),
            'workflow.confirm_safety_check' => __('Safety check confirmed'),
            'workflow.escalate' => __('Escalated to the radiologist'),
            'workflow.record_decision' => __('Radiologist decision recorded'),
            'workflow.acknowledge_decision' => __('Decision acknowledged'),
            'workflow.record_acquisition' => __('Acquisition recorded (simulated)'),
            'workflow.close_case' => __('Case closed'),
            'workflow.refer_mr_safety' => __('Referred to the MR safety team'),
        ][$type] ?? (str_starts_with($type, 'workflow.')
            ? __(ucfirst(str_replace('_', ' ', substr($type, 9))))
            : $type);
    }

    /**
     * Care timeline: Preparation → Screening → Protocol → Acquisition → Report → Follow-up, derived only from
     * recorded state (case state, signed report versions, follow-up items, open urgent alerts). A stage is "done"
     * only when the system recorded its completion. Owners are role labels; patients see "your care team".
     *
     * @return array{stages: list<array{key:string,label:string,status:string,owner:?string,note:?string}>, current: ?string, urgent: bool, canceled: bool}
     */
    public function careTimeline(ImagingCase $case, bool $forPatient = false): array
    {
        $s = $case->state;
        $policy = WorkflowPolicy::for($case);
        $urgent = $this->urgency->isActive($case);
        $canceled = $s === CaseState::Canceled;
        $at = fn (CaseState ...$states) => in_array($s, $states, true);
        $screeningStates = [CaseState::IntakeSubmitted, CaseState::NursingReview, CaseState::InformationRequired];
        $protocolStates = [CaseState::ProtocolReview, CaseState::ProtocolAssigned, CaseState::Escalated, CaseState::Hold, CaseState::DecisionRecorded];
        $acquired = $at(CaseState::AcquisitionComplete, CaseState::Complete);

        $signed = ReportVersion::where('imaging_case_id', $case->id)->whereIn('status', ['final', 'amended'])->exists();
        $released = ReportVersion::where('imaging_case_id', $case->id)->whereNotNull('released_at')->exists();
        $items = FollowupItem::where('imaging_case_id', $case->id)->pluck('status');
        $itemsClosed = $items->isNotEmpty() && $items->every(fn ($st) => in_array($st, ['RESOLVED', 'REJECTED', 'SUPERSEDED'], true))
            && $items->contains('RESOLVED');
        // Follow-up NOT APPLICABLE (Sprint 5): the signed report was reviewed and nothing needs following up — every
        // proposal was rejected by the radiologist, or an extraction found no explicit recommendation. Never "pending" forever.
        $lastSigned = ReportVersion::where('imaging_case_id', $case->id)->whereIn('status', ['final', 'amended'])->max('created_at');
        $reviewedNone = $signed && $items->every(fn ($st) => in_array($st, ['REJECTED', 'SUPERSEDED', 'RESOLVED'], true)) && $lastSigned
            && AuditEvent::where('imaging_case_id', $case->id)->where('event_type', 'aftersign.no_followup_confirmed')->where('created_at', '>=', $lastSigned)->exists();
        // Only human acts count: at least one radiologist rejection (amendment supersessions are not reviews), or an
        // explicit "no follow-up needed" confirmation after the latest signature (R08).
        $notApplicable = $signed && (($items->contains('REJECTED') && $items->every(fn ($st) => in_array($st, ['REJECTED', 'SUPERSEDED'], true))) || $reviewedNone);

        $role = fn (string $r) => $forPatient ? __('Your care team') : Role::from($r)->label();
        $protocolOwner = match ($s) {
            CaseState::Escalated, CaseState::Hold => $role('radiologist'),
            CaseState::ProtocolReview => $role($policy->protocolActor()->value),
            default => $role('technologist'),
        };

        $stage = function (string $key, string $label, bool $done, bool $current, ?string $owner, ?string $note = null) use ($urgent, $canceled, $s) {
            $status = $done ? 'done' : ($current ? 'current' : 'upcoming');
            if ($current && ($urgent || in_array($s, [CaseState::Hold, CaseState::InformationRequired], true))) {
                $status = 'blocked';
            }
            if ($canceled && ! $done) {
                $status = 'canceled';
            }

            return ['key' => $key, 'label' => $label, 'status' => $status, 'owner' => $status === 'upcoming' || $status === 'done' ? null : $owner, 'note' => $status === 'upcoming' ? null : $note];
        };

        $stages = [
            $stage('preparation', $forPatient ? __('Preparation') : __('Preparation'), $s !== CaseState::Draft && ! $canceled || ($canceled && $case->intake_submitted_at), $s === CaseState::Draft, $forPatient ? __('You') : $role('patient'),
                $s === CaseState::Draft ? __('Pre-screening not submitted yet.') : null),
            $stage('screening', __('Screening'), ! $at(CaseState::Draft, ...$screeningStates) && ! $canceled, $at(...$screeningStates), $role('nurse'),
                $s === CaseState::InformationRequired ? __('More information is needed before the exam can proceed.') : null),
            $stage('protocol', __('Protocol'), $at(CaseState::ReadyForAcquisition, CaseState::AcquisitionComplete, CaseState::Complete), $at(...$protocolStates), $protocolOwner,
                match ($s) {
                    CaseState::Escalated => __('Escalated to the radiologist.'),
                    CaseState::Hold => __('On hold: new safety information needs re-review.'),
                    CaseState::DecisionRecorded => __('Radiologist decision recorded; the technologist acknowledges it.'),
                    default => null,
                }),
            $stage('acquisition', $forPatient ? __('Your scan') : __('Acquisition'), $acquired, $s === CaseState::ReadyForAcquisition, $role('technologist')),
            // A signed report is not automatically available to the patient: for the patient, "done" means released.
            $forPatient
                ? $stage('report', __('Report'), $released, $acquired && ! $released, $role('radiologist'),
                    $released ? __('Your report is available.') : ($signed ? __('Your report is complete. Your care team will share it according to your imaging center\'s policy.') : __('Your report is being prepared.')))
                : $stage('report', __('Report'), $signed, $acquired && ! $signed, $role('radiologist'),
                    $acquired && ! $signed ? __('Awaiting a signed report.') : ($signed && ! $released ? __('Signed; not released to the patient yet.') : null)),
            $notApplicable
                ? ['key' => 'followup', 'label' => __('Follow-up'), 'status' => 'not_applicable', 'owner' => null,
                    'note' => $reviewedNone ? __('Not applicable: no explicit recommendation in the signed report.') : __('Not applicable: every proposed item was rejected by the radiologist.')]
                : $stage('followup', __('Follow-up'), $itemsClosed, $signed && ! $itemsClosed, $forPatient ? __('Your care team') : $role('radiologist'),
                    $signed && $items->isEmpty() ? ($forPatient ? null : __('No follow-up items recorded yet.')) : null),
        ];
        // The journey starts with the requisition when one is linked to the case (recorded fact, never assumed).
        $order = ImagingOrder::where('imaging_case_id', $case->id)->latest('id')->first();
        if ($order) {
            array_unshift($stages, ['key' => 'order', 'label' => __('Exam requested'), 'status' => 'done',
                'owner' => $forPatient ? null : __('Requesting physician'),
                'note' => $forPatient ? __('Your exam request was received.') : __('Requisition :ref (:status).', ['ref' => $order->reference, 'status' => __(str_replace('_', ' ', $order->status))])]);
        }
        if ($urgent && ! $canceled) {
            foreach ($stages as &$st) {
                if (in_array($st['status'], ['current', 'blocked'], true)) {
                    $st['status'] = 'blocked';
                    $st['note'] = $forPatient ? __('Your care team has been alerted.')
                        : ($this->urgency->openAlert($case)?->stage === 'referred'
                            ? __('Urgent alert: physician review requested; the alert stays open until it is resolved.')
                            : __('Urgent alert open: assess and resolve before routine steps.'));
                    break;
                }
            }
            unset($st);
        }
        $current = collect($stages)->first(fn ($st) => in_array($st['status'], ['current', 'blocked'], true))['key'] ?? null;

        return ['stages' => $stages, 'current' => $current, 'urgent' => $urgent, 'canceled' => $canceled];
    }

    /** Patient journey tracker (pizza-tracker style; no time estimates). */
    public function journey(ImagingCase $case): array
    {
        $physicianFirst = $case->preset === WorkflowPreset::PhysicianFirst;
        $steps = $physicianFirst
            ? [__('Pre-screening'), __('Nursing check'), __('Radiologist protocol review'), __('Safety check'), __('Ready for your scan'), __('Scan done')]
            : [__('Pre-screening'), __('Nursing check'), __('Protocol & safety check'), __('Ready for your scan'), __('Scan done')];

        $s = $case->state;
        $idx = match (true) {
            $s === CaseState::Draft => 0,
            in_array($s, [CaseState::IntakeSubmitted, CaseState::NursingReview, CaseState::InformationRequired], true) => 1,
            $s === CaseState::ProtocolReview => 2,
            in_array($s, [CaseState::ProtocolAssigned, CaseState::Escalated, CaseState::DecisionRecorded, CaseState::Hold], true) => $physicianFirst ? 3 : 2,
            $s === CaseState::ReadyForAcquisition => $physicianFirst ? 4 : 3,
            in_array($s, [CaseState::AcquisitionComplete, CaseState::Complete], true) => count($steps),
            default => 0,
        };

        $note = match ($s) {
            CaseState::Escalated, CaseState::Hold => __('A clinician is reviewing your information. The team will contact you if anything is needed.'),
            CaseState::InformationRequired => __('The care team needs a bit more information. They may contact you.'),
            CaseState::Canceled => __('This exam is not going ahead as planned. Your care team will contact you.'),
            default => null,
        };

        return ['steps' => $steps, 'current' => $idx, 'note' => $note, 'canceled' => $s === CaseState::Canceled];
    }

    /** Patient view: own answers only (no staff notes, rules, or decision details). */
    public function patientView(ImagingCase $case): array
    {
        $case->loadMissing('patient', 'institution');
        $current = $this->facts->current($case);
        $questions = [];
        foreach (FactCatalog::patientQuestionsFor($case) as $key => $def) {
            $f = $current[$key] ?? null;
            $questions[] = [
                'key' => $key,
                'label' => __($def['label']),
                'question' => $def['question'] ? __($def['question']) : null,
                'type' => $def['type'],
                'required' => $def['required'],
                'value' => $f?->value,
                'source' => $f?->source_type->value,
                'confirmedByStaff' => $f?->source_type === FactSource::StaffConfirmed,
                'group' => $def['group'],
                'groupLabel' => __($def['group']),
                'why' => isset($def['why']) ? __($def['why']) : null,
            ];
        }
        $drafts = CaseFact::where('imaging_case_id', $case->id)->where('status', 'draft')->get()
            ->filter(fn ($f) => FactCatalog::get($f->key)['patient'] ?? false)
            ->map(fn ($f) => ['id' => $f->id, 'key' => $f->key, 'label' => __(FactCatalog::get($f->key)['label']), 'value' => $f->value])->values();

        $urgent = $this->urgency->isActive($case);
        $openAlert = $this->urgency->openAlert($case);

        return [
            'case' => [
                'id' => $case->id,
                'reference' => $case->reference,
                'examName' => __($case->exam_name),
                'scheduledAt' => $case->scheduled_at?->toIso8601String(),
                'institution' => $case->institution->name,
                'state' => $case->state->value,
                'stateLabel' => $case->state === CaseState::Draft ? __('Pre-screening to complete') : __('Pre-screening submitted — still subject to verification and clinician review'),
                'version' => $case->version,
                'contrast' => $case->contrast,
                'modality' => $case->modality,
                'patientName' => $case->patient->name,
                'firstName' => explode(' ', trim($case->patient->name))[0],
            ],
            'canEdit' => $case->state === CaseState::Draft,
            // Post-exam task (symptoms reported after the case was closed): status only, never clinical detail.
            'postExamTask' => ($t = CareTask::where('imaging_case_id', $case->id)->latest('id')->first())
                ? ['status' => $t->status, 'createdAt' => $t->created_at->toIso8601String(), 'resolvedAt' => $t->resolved_at?->toIso8601String()] : null,
            // "Learn more": public patient-education sources, shown as links with their original language and editorial
            // status (never presented as reviewed instructions for this patient).
            'learnMore' => EvidenceSource::where('audience', 'patient')->orderBy('id')->get()
                ->map(fn ($s) => ['id' => $s->id, 'title' => $s->title, 'publisher' => $s->organization, 'url' => $s->url, 'language' => 'en', 'status' => $s->status])->values(),
            'questions' => $questions,
            'myQuestions' => PatientQuestion::with('answerer')->where('imaging_case_id', $case->id)->orderByDesc('id')->get()->map->present()->values(),
            'facility' => FacilityGuide::for($case->institution),
            'drafts' => $drafts,
            'journey' => $this->journey($case),
            'care' => $this->careTimeline($case, true),
            'urgent' => $urgent,
            'urgentAlert' => $openAlert ? ['raisedAt' => $openAlert->created_at?->toIso8601String(), 'source' => $openAlert->source, 'stage' => $openAlert->stage] : null,
            'messages' => $case->messages()->where('channel', 'patient')->orderBy('id')->get()
                ->map(fn ($m) => ['id' => $m->id, 'author' => $m->author, 'body' => $m->body, 'payload' => $m->payload, 'agentRunId' => $m->agent_run_id, 'createdAt' => $m->created_at?->toIso8601String()]),
        ];
    }

    /** Worklist priority: 0 urgent, 1 on hold, 2 needs a clinician (escalated / info required), 3 routine, 4 closed. */
    public static function priority(ImagingCase $case, bool $urgent): int
    {
        return match (true) {
            $urgent => 0, // an open urgent alert stays first, even on a cancelled or closed case
            $case->state->isTerminal() => 4,
            $case->state === CaseState::Hold => 1,
            in_array($case->state, [CaseState::Escalated, CaseState::InformationRequired], true) => 2,
            default => 3,
        };
    }

    public static function priorityLabel(int $p): string
    {
        return __(['Urgent alert', 'On hold — re-review', 'Needs a clinician', 'Routine', 'Closed'][$p] ?? 'Routine');
    }

    /** Who actually acts next on this case (role, and the assigned person when there is one). */
    public function ownerFor(ImagingCase $case): ?string
    {
        $policy = WorkflowPolicy::for($case);
        $role = match ($case->state) {
            CaseState::Draft => 'patient',
            CaseState::IntakeSubmitted, CaseState::NursingReview, CaseState::InformationRequired => 'nurse',
            CaseState::ProtocolReview => $policy->protocolActor()->value,
            CaseState::ProtocolAssigned, CaseState::DecisionRecorded, CaseState::ReadyForAcquisition, CaseState::AcquisitionComplete => 'technologist',
            CaseState::Escalated => 'radiologist',
            CaseState::Hold => $policy->protocolActor()->value === 'radiologist' ? 'radiologist' : 'technologist',
            default => null,
        };
        if ($role === null) {
            return null;
        }
        $label = Role::from($role)->label();
        $assigned = $role === 'patient' ? null : User::find($case->{'assigned_'.$role.'_id'} ?? null);

        return $assigned ? $label.' · '.$assigned->name : $label;
    }

    public function worklistRow(ImagingCase $case, ?Role $role = null): array
    {
        $case->loadMissing('patient', 'latestScreening', 'protocol');

        $urgent = $this->urgency->isActive($case);

        return [
            'id' => $case->id,
            'reference' => $case->reference,
            'urgent' => $urgent,
            'urgentStage' => $urgent ? $this->urgency->openAlert($case)?->stage : null,
            'priority' => self::priority($case, $urgent),
            'priorityLabel' => self::priorityLabel(self::priority($case, $urgent)),
            'patient' => $case->patient->name,
            'age' => $case->patient->ageOn(),
            'sex' => $case->patient->sex,
            'exam' => __($case->exam_name),
            'state' => $case->state->value,
            'stateLabel' => $case->state->label(),
            'stateTone' => $case->state->tone(),
            'screening' => $case->latestScreening?->status,
            'protocol' => $case->protocol?->code,
            'version' => $case->version,
            'isSandbox' => $case->is_sandbox,
            'scenario' => $case->scenario,
            'scheduledAt' => $case->scheduled_at?->toIso8601String(),
            'updatedAt' => $case->updated_at?->toIso8601String(),
        ];
    }
}
