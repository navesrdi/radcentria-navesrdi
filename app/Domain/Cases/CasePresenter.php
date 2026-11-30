<?php

namespace App\Domain\Cases;

use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowEngine;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\AuditEvent;
use App\Models\CaseFact;
use App\Models\EvidenceSource;
use App\Models\ImagingCase;
use App\Models\Protocol;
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
    ) {}

    public function header(ImagingCase $case): array
    {
        $case->loadMissing('patient', 'institution', 'protocol');

        return [
            'id' => $case->id,
            'reference' => $case->reference,
            'examName' => $case->exam_name,
            'examCode' => $case->exam_code,
            'modality' => $case->modality,
            'contrast' => $case->contrast,
            'indication' => $case->clinical_indication,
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
                'sex' => $case->patient->sex,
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
            'label' => $def['label'] ?? $f->key,
            'value' => $f->value,
            'unit' => $f->unit,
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
            if (($def['femaleOnly'] ?? false) && $case->patient->sex !== 'F') {
                continue;
            }
            $history = $all->where('key', $key)->where('status', 'active')->values();
            $out[] = [
                'key' => $key,
                'label' => $def['label'],
                'group' => $def['group'],
                'type' => $def['type'],
                'options' => $def['options'] ?? null,
                'unit' => $def['unit'] ?? null,
                'safety' => $def['safety'],
                'required' => in_array($key, FactCatalog::requiredKeys($case->patient), true),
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
        $evidence = EvidenceSource::where('audience', 'professional')->orderBy('id')->get()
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

        return [
            'case' => $this->header($case),
            'policy' => $policy->toArray(),
            'actions' => $this->engine->availableActions($case, $user),
            'facts' => $this->staffFacts($case),
            'drafts' => CaseFact::where('imaging_case_id', $case->id)->where('status', 'draft')->get()->map(fn ($f) => $this->fact($f)),
            'screening' => $screening,
            'evidence' => $evidence,
            'protocols' => Protocol::where('institution_id', $case->institution_id)->orderBy('code')->get()->map(fn ($p) => $this->protocol($p)),
            'escalations' => $escalations,
            'decisions' => $decisions,
            'changesSinceIntake' => $this->changesSinceIntake($case),
            'timeline' => $this->timeline($case),
            'messages' => $case->messages()->where('channel', $user->role->value)->orderBy('id')->get()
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
            ->map(fn ($f) => $this->fact($f) + [
                'previousValue' => $f->supersedes?->value,
                'previousSource' => $f->supersedes?->source_type?->label(),
                'changed' => $f->supersedes ? $f->supersedes->value !== $f->value : true,
            ])->all();
    }

    public function timeline(ImagingCase $case): array
    {
        return AuditEvent::with('actor')->where('imaging_case_id', $case->id)->orderBy('id')->get()->map(fn ($e) => [
            'id' => $e->id,
            'type' => $e->event_type,
            'label' => self::eventLabel($e->event_type),
            'actor' => $e->actor?->name ?? 'System',
            'role' => $e->actor_role,
            'fields' => $e->changed_fields ?? [],
            'from' => $e->from_state,
            'to' => $e->to_state,
            'version' => $e->case_version,
            'at' => $e->created_at?->toIso8601String(),
        ])->all();
    }

    public static function eventLabel(string $type): string
    {
        return [
            'facts.recorded' => 'Facts recorded',
            'facts.proposed' => 'Assistant proposed answers (awaiting confirmation)',
            'decision.marked_stale' => 'Decision marked stale (new safety information)',
            'workflow.hold' => 'Case placed on hold for re-review',
            'passport.issued' => 'Imaging Passport issued',
            'passport.revoked' => 'Imaging Passport revoked',
            'passport.redeemed' => 'Imaging Passport redeemed by staff',
            'passport.redeem_denied' => 'Passport redemption denied',
            'agent.run' => 'AI assistant run',
            'fhir.imported' => 'Imported from SIIM FHIR',
        ][$type] ?? (str_starts_with($type, 'workflow.')
            ? ucfirst(str_replace('_', ' ', substr($type, 9)))
            : $type);
    }

    /** Patient journey tracker (pizza-tracker style; no time estimates). */
    public function journey(ImagingCase $case): array
    {
        $physicianFirst = $case->preset === WorkflowPreset::PhysicianFirst;
        $steps = $physicianFirst
            ? ['Pre-screening', 'Nursing check', 'Radiologist protocol review', 'Safety check', 'Ready for your scan', 'Scan done']
            : ['Pre-screening', 'Nursing check', 'Protocol & safety check', 'Ready for your scan', 'Scan done'];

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
            CaseState::Escalated, CaseState::Hold => 'A radiologist is reviewing your information. The team will contact you if anything is needed.',
            CaseState::InformationRequired => 'The care team needs a bit more information. They may contact you.',
            CaseState::Canceled => 'This exam is not going ahead as planned. Your care team will contact you.',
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
        foreach (FactCatalog::patientQuestions($case->patient) as $key => $def) {
            $f = $current[$key] ?? null;
            $questions[] = [
                'key' => $key,
                'label' => $def['label'],
                'question' => $def['question'],
                'type' => $def['type'],
                'required' => $def['required'],
                'value' => $f?->value,
                'source' => $f?->source_type->value,
                'confirmedByStaff' => $f?->source_type === FactSource::StaffConfirmed,
            ];
        }
        $drafts = CaseFact::where('imaging_case_id', $case->id)->where('status', 'draft')->get()
            ->filter(fn ($f) => FactCatalog::get($f->key)['patient'] ?? false)
            ->map(fn ($f) => ['id' => $f->id, 'key' => $f->key, 'label' => FactCatalog::get($f->key)['label'], 'value' => $f->value])->values();

        $urgent = ($current['urgent_symptoms']->value ?? null) === 'yes';

        return [
            'case' => [
                'id' => $case->id,
                'reference' => $case->reference,
                'examName' => $case->exam_name,
                'scheduledAt' => $case->scheduled_at?->toIso8601String(),
                'institution' => $case->institution->name,
                'state' => $case->state->value,
                'stateLabel' => $case->state === CaseState::Draft ? 'Pre-screening to complete' : 'Pre-screening submitted — still subject to verification and clinician review',
                'version' => $case->version,
                'contrast' => $case->contrast,
                'patientName' => $case->patient->name,
            ],
            'canEdit' => $case->state === CaseState::Draft,
            'questions' => $questions,
            'drafts' => $drafts,
            'journey' => $this->journey($case),
            'urgent' => $urgent,
            'prep' => EvidenceSource::where('audience', 'patient')->orderBy('id')->get()->map(fn ($s) => EvidenceCatalog::card($s)),
            'messages' => $case->messages()->where('channel', 'patient')->orderBy('id')->get()
                ->map(fn ($m) => ['id' => $m->id, 'author' => $m->author, 'body' => $m->body, 'payload' => $m->payload, 'agentRunId' => $m->agent_run_id, 'createdAt' => $m->created_at?->toIso8601String()]),
        ];
    }

    public function worklistRow(ImagingCase $case, ?Role $role = null): array
    {
        $case->loadMissing('patient', 'latestScreening', 'protocol');

        return [
            'id' => $case->id,
            'reference' => $case->reference,
            'patient' => $case->patient->name,
            'age' => $case->patient->ageOn(),
            'sex' => $case->patient->sex,
            'exam' => $case->exam_name,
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
