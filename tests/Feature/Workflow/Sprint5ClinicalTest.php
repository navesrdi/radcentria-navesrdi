<?php

use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\PolicyVersioning;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\WorkflowPreset;
use App\Models\AuditEvent;
use App\Models\ClinicianDecision;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\Protocol;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => seedDemo());

function s5Protocol(ImagingCase $case, string $code = 'CT-AP-IV'): Protocol
{
    return Protocol::where('institution_id', $case->institution_id)->where('code', $code)->firstOrFail();
}

/** SP routine case validated by nursing, protocol authorized by the radiologist, safety check confirmed: READY_FOR_ACQUISITION. */
function s5Ready(): ImagingCase
{
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
    $tech = demoUser('demo-sp', 'technologist');
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => s5Protocol($case)->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionMissing('error');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);

    return $case;
}

function s5SetInstitutionPolicy(ImagingCase $case, array $settings): array
{
    $inst = Institution::find($case->institution_id);
    $inst->settings = array_merge($inst->settings ?? [], $settings);
    $inst->save();

    return app(PolicyVersioning::class)->applyToActiveCases($inst->refresh(), null, null);
}

// ---------- 1.1 Individual blocking findings ----------

it('lists every simultaneous blocking finding individually, even when a toggle would hide the aggregate', function () {
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
    // Toggle that used to exempt everything not on the list: review only "specific flags", with an empty list.
    s5SetInstitutionPolicy($case, ['physician_review_trigger' => 'specific_flags', 'review_flags' => []]);
    staffFacts(demoUser('demo-sp', 'nurse'), $case, [['key' => 'prior_contrast_reaction', 'value' => 'yes']])->assertSessionMissing('error');

    $blockers = app(ClinicalGuard::class)->exceptionBlockers($case->refresh());
    expect(collect($blockers)->contains(fn ($b) => str_contains($b, '[allergy.prior_reaction]')))->toBeTrue('prior reaction must block')
        ->and(collect($blockers)->contains(fn ($b) => str_contains($b, '[allergy.details_incomplete]')))->toBeTrue('incomplete details must block on their own');

    // Each finding blocks on its own: the radiologist cannot use a routine assignment, and nothing progresses.
    $tech = demoUser('demo-sp', 'technologist');
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => s5Protocol($case)->id, 'reason' => 'Routine assignment (synthetic).'])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'Record decision'));
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);
});

it('never lets a toggle waive a mandatory review rule', function () {
    $policy = new WorkflowPolicy(WorkflowPreset::StandingProtocol, WorkflowPolicy::defaults(WorkflowPreset::StandingProtocol)
        + ['physician_review_trigger' => 'specific_flags', 'review_flags' => []]);
    $policy = new WorkflowPolicy($policy->preset, array_merge($policy->settings, ['physician_review_trigger' => 'specific_flags', 'review_flags' => []]));
    foreach (['allergy.prior_reaction', 'renal.dialysis', 'renal.aki', 'renal.egfr_below_threshold', 'medication.metformin_renal', 'pregnancy.possible'] as $id) {
        expect($policy->findingNeedsResolution(['ruleId' => $id, 'outcome' => 'CLINICIAN_REVIEW_REQUIRED', 'mandatoryReview' => true]))->toBeTrue($id);
    }
    foreach (['INFORMATION_REQUIRED', 'OUT_OF_SCOPE', 'URGENT_HANDOFF'] as $o) {
        expect($policy->findingNeedsResolution(['ruleId' => 'x', 'outcome' => $o]))->toBeTrue($o);
    }
    // Every CLINICIAN_REVIEW rule in the CT rule set is mandatory.
    $review = collect(ScreeningEngine::ruleSet()['rules'])->filter(fn ($r) => $r['outcome']->value === 'CLINICIAN_REVIEW_REQUIRED');
    expect($review->every(fn ($r) => $r['mandatoryReview'] ?? false))->toBeTrue();
});

it('binds a radiologist decision to the findings it reviewed, the facts and the policy version', function () {
    $case = scenarioCase('demo-sp', 'worked_example'); // PROTOCOL_REVIEW: prior reaction, details unknown
    $rad = demoUser('demo-sp', 'radiologist');
    act($rad, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => s5Protocol($case)->id, 'reason' => 'Reviewed history; simulated plan.'])->assertSessionMissing('error');
    $d = ClinicianDecision::where('imaging_case_id', $case->id)->latest('id')->first();
    expect($d->reviewed_findings)->toContain('allergy.prior_reaction')
        ->and($d->facts_fingerprint)->toBe(ClinicalGuard::factsFingerprint($case->refresh()))
        ->and($d->policy_version)->toBe($case->policy_version);
    expect(app(ClinicalGuard::class)->exceptionBlockers($case))->toBe([]);

    // A decision without a binding (legacy) covers nothing: a fresh review is required.
    DB::table('clinician_decisions')->where('id', $d->id)->update(['reviewed_findings' => null]); // legacy row (decisions are immutable in the app)
    expect(app(ClinicalGuard::class)->exceptionBlockers($case->refresh()))->not->toBe([]);
    act(demoUser('demo-sp', 'technologist'), $case, 'acknowledge_decision')->assertSessionHas('error');
});

it('does not let a decision cover a finding that appeared after it', function () {
    $case = scenarioCase('demo-sp', 'worked_example');
    act(demoUser('demo-sp', 'radiologist'), $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => s5Protocol($case)->id, 'reason' => 'ok (simulated)'])->assertSessionMissing('error');
    $d = ClinicianDecision::where('imaging_case_id', $case->id)->latest('id')->first();
    // Simulate a finding the radiologist never saw (e.g. a lab that aged out): remove it from the reviewed list.
    DB::table('clinician_decisions')->where('id', $d->id)->update(['reviewed_findings' => json_encode(array_values(array_diff($d->reviewed_findings, ['allergy.prior_reaction'])))]);
    $blockers = app(ClinicalGuard::class)->exceptionBlockers($case->refresh());
    expect(collect($blockers)->contains(fn ($b) => str_contains($b, '[allergy.prior_reaction]')))->toBeTrue();
});

it('revalidates acquisition on the server even when the state says READY_FOR_ACQUISITION', function () {
    $case = s5Ready();
    // Bypass the workflow (as a corrupted or stale client would assume): a safety fact appears without a re-review.
    app(FactService::class)->record($case, demoUser('demo-sp', 'nurse'), FactSource::StaffConfirmed, [['key' => 'dialysis', 'value' => 'yes']], null);
    ImagingCase::where('id', $case->id)->update(['state' => CaseState::ReadyForAcquisition->value]);
    act(demoUser('demo-sp', 'technologist'), $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, '[renal.dialysis]'));
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);
});

// ---------- 1.2 Clinical unknowns ----------

it('never treats unknown dialysis, AKI or metformin as negative, even with a recent eGFR', function () {
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
    staffFacts(demoUser('demo-sp', 'nurse'), $case, [
        ['key' => 'dialysis', 'value' => 'unknown'],
        ['key' => 'recent_aki', 'value' => 'unknown'],
        ['key' => 'metformin', 'value' => 'unknown'],
    ])->assertSessionMissing('error');
    $r = app(ScreeningEngine::class)->evaluate($case->refresh());
    expect($r['status']->value)->not->toBe('SCREENING_COMPLETE')
        ->and(collect($r['findings'])->pluck('ruleId'))->toContain('required.unknown_answer')
        ->and($r['factStates']['dialysis'])->toBe('unknown')
        ->and($r['factStates']['metformin'])->toBe('unknown');
    $msg = collect($r['findings'])->firstWhere('ruleId', 'required.unknown_answer')['message'];
    expect(str_contains($msg, 'dialysis') && str_contains($msg, 'metformin') && str_contains($msg, 'Acute kidney injury'))->toBeTrue($msg);
});

it('distinguishes positive, negative, unknown, not collected and conflicting answers', function () {
    $case = scenarioCase('demo-sp', 'hero');
    $facts = app(FactService::class);
    $facts->record($case, null, FactSource::PatientReported, [['key' => 'kidney_disease', 'value' => 'no'], ['key' => 'diabetes', 'value' => 'yes'], ['key' => 'metformin', 'value' => 'unknown']], null);
    $facts->record($case->refresh(), null, FactSource::Imported, [['key' => 'kidney_disease', 'value' => 'yes']], null, 'synthetic EHR');
    $r = app(ScreeningEngine::class)->evaluate($case->refresh());
    expect($r['factStates']['kidney_disease'])->toBe('conflicting')
        ->and($r['factStates']['diabetes'])->toBe('positive')
        ->and($r['factStates']['metformin'])->toBe('unknown')
        ->and($r['factStates']['dialysis'])->toBe('not_collected')
        ->and(collect($r['findings'])->pluck('ruleId'))->toContain('facts.conflicting');

    // A staff confirmation resolves the conflict (the history is kept).
    $facts->record($case->refresh(), demoUser('demo-sp', 'nurse'), FactSource::StaffConfirmed, [['key' => 'kidney_disease', 'value' => 'yes']], null);
    $r = app(ScreeningEngine::class)->evaluate($case->refresh());
    expect($r['factStates']['kidney_disease'])->toBe('positive')
        ->and(collect($r['findings'])->pluck('ruleId'))->not->toContain('facts.conflicting');
});

// ---------- 1.4 Policy versioning ----------

it('pins the policy per case and applies a change explicitly: a new consent requirement holds a ready case', function () {
    $case = s5Ready();
    expect($case->policy_version)->toBe(1);
    $r = s5SetInstitutionPolicy($case, ['consent_required' => true]);
    $case->refresh();

    expect($r['applied'])->toBeGreaterThanOrEqual(1)
        ->and($case->policy_version)->toBe(2)
        ->and(WorkflowPolicy::for($case)->settings['consent_required'])->toBeTrue()
        ->and(WorkflowPolicy::for($case)->protocolActor()->value)->toBe('radiologist')
        ->and($case->state)->toBe(CaseState::Hold) // the assignment was made under rules without the consent requirement
        ->and($case->decisions()->latest('id')->first()->is_stale)->toBeTrue();
    expect(AuditEvent::where('imaging_case_id', $case->id)->where('event_type', 'policy.applied')->exists())->toBeTrue();
    act(demoUser('demo-sp', 'technologist'), $case, 'record_acquisition')->assertSessionHas('error');
    // Closed cases are untouched.
    expect(ImagingCase::where('state', 'COMPLETE')->where('policy_version', '>', 1)->exists())->toBeFalse();
});

it('applies a legacy technologist setting explicitly, marks the old decision stale and keeps the radiologist authorizing', function () {
    $case = scenarioCase('demo-us', 'worked_example'); // PROTOCOL_REVIEW with review flags
    $rad = demoUser('demo-us', 'radiologist');
    act($rad, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => s5Protocol($case)->id, 'reason' => 'Reviewed (simulated).'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::DecisionRecorded);

    // Legacy / hand-edited settings naming the technologist: still a policy change (new version, stale decision)...
    s5SetInstitutionPolicy($case, ['protocol_assignment_actor' => 'technologist']);
    $case->refresh();
    expect($case->state)->toBe(CaseState::Hold)
        ->and($case->policy_version)->toBe(2)
        ->and($case->decisions()->latest('id')->first()->is_stale)->toBeTrue()
        // ...but it never moves protocol authorization away from the radiologist.
        ->and(WorkflowPolicy::for($case)->protocolActor()->value)->toBe('radiologist');
    act(demoUser('demo-us', 'technologist'), $case, 'select_protocol', ['protocol_id' => s5Protocol($case)->id])->assertForbidden();
    act(demoUser('demo-us', 'technologist'), $case, 'acknowledge_decision')->assertSessionHas('error');
    act($rad, $case, 'record_decision', ['decision' => 'approve', 'reason' => 'Re-reviewed under policy v2 (simulated).'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::DecisionRecorded);
});

it('does not change the policy of a case when nothing relevant changed', function () {
    $case = s5Ready();
    $r = s5SetInstitutionPolicy($case, []);
    expect($r['applied'])->toBe(0)->and($case->refresh()->policy_version)->toBe(1)->and($case->state)->toBe(CaseState::ReadyForAcquisition);
});

it('requires the radiologist to tick every blocking finding explicitly (R03): none, partial or unknown ticks are refused', function () {
    $case = scenarioCase('demo-sp', 'worked_example'); // PROTOCOL_REVIEW, several findings
    $rad = demoUser('demo-sp', 'radiologist');
    $open = app(ClinicalGuard::class)->reviewableFindingIds($case);
    expect(count($open))->toBeGreaterThan(1);
    $base = ['decision' => 'approve', 'protocol_id' => s5Protocol($case)->id, 'reason' => 'Reviewed (simulated).'];
    act($rad, $case, 'record_decision', $base + ['reviewed_findings' => []])->assertSessionHas('error', fn ($e) => str_contains($e, 'Review each blocking finding'));
    act($rad, $case, 'record_decision', $base + ['reviewed_findings' => [$open[0]]])->assertSessionHas('error', fn ($e) => str_contains($e, $open[1]));
    act($rad, $case, 'record_decision', $base + ['reviewed_findings' => [...$open, 'invented.rule']])->assertSessionHas('error', fn ($e) => str_contains($e, 'invented.rule'));
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);
    act($rad, $case, 'record_decision', $base + ['reviewed_findings' => $open])->assertSessionMissing('error');
    expect(ClinicianDecision::where('imaging_case_id', $case->id)->latest('id')->first()->reviewed_findings)->toBe($open);
    // "Request information" needs no ticks (it resolves nothing).
});
