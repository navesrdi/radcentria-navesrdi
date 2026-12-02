<?php

use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Safety\UrgencyService;
use App\Domain\Screening\Egfr;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowException;
use App\Models\CaseFact;
use App\Models\ClinicianDecision;
use App\Models\ImagingCase;
use App\Models\Protocol;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(fn () => seedDemo());

function protocolCode(int $institutionId, string $code): Protocol
{
    return Protocol::where('institution_id', $institutionId)->where('code', $code)->firstOrFail();
}

/** SP routine case taken through nursing, ready for the radiologist to authorize the protocol. */
function routineAtProtocolReview(): ImagingCase
{
    $case = scenarioCase('demo-sp', 'routine');

    return app(ScenarioFactory::class)->nurseValidate($case, 0.9);
}

function routineReady(): ImagingCase
{
    $case = routineAtProtocolReview();
    $tech = demoUser('demo-sp', 'technologist');
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => protocolCode($case->institution_id, 'CT-AP-IV')->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionMissing('error');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);

    return $case;
}

// ---------- 2.1 Central clinical guard ----------

it('never lets an urgent case reach acquisition (audit 2.1: URGENT_HANDOFF reached ACQUISITION_COMPLETE)', function () {
    $case = routineReady();
    $tech = demoUser('demo-sp', 'technologist');

    app(UrgencyService::class)->raise($case, $case->patient->user ?? demoUser('demo-sp', 'patient'), 'patient_button');
    expect($case->refresh()->state)->toBe(CaseState::Hold); // ready + new safety fact -> HOLD

    act($tech, $case, 'record_acquisition')->assertSessionHas('error');
    expect($case->refresh()->state)->not->toBe(CaseState::AcquisitionComplete);
});

it('blocks protocol authorization and the safety check while an urgent alert is open, even without a state change', function () {
    $case = routineAtProtocolReview();
    $tech = demoUser('demo-sp', 'technologist');
    $rad = caseRadiologist($case);
    $iv = protocolCode($case->institution_id, 'CT-AP-IV');

    // An alert raised at protocol review changes no state, yet the radiologist cannot authorize past it.
    app(UrgencyService::class)->raise($case->refresh(), null, 'staff', 'Patient unwell in waiting room');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);
    act($rad, $case, 'select_protocol', ['protocol_id' => $iv->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionHas('error', fn ($e) => str_contains($e, 'urgent'));
    act($rad, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => $iv->id, 'reason' => 'Simulated approval'])->assertSessionHas('error', fn ($e) => str_contains($e, 'urgent'));
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview)->and($case->protocol_id)->toBeNull();

    // The guard does not rely on the state: even a case sitting in PROTOCOL_ASSIGNED (e.g. legacy data) cannot pass
    // the safety check while the alert is open.
    ImagingCase::where('id', $case->id)->update(['state' => CaseState::ProtocolAssigned->value, 'protocol_id' => $iv->id]);
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error', fn ($e) => str_contains($e, 'urgent'));
    expect($case->refresh()->state)->toBe(CaseState::ProtocolAssigned);
});

it('blocks closing while an urgent alert is open, even without a state change', function () {
    $case = routineReady();
    $tech = demoUser('demo-sp', 'technologist');
    act($tech, $case, 'record_acquisition')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::AcquisitionComplete);

    app(UrgencyService::class)->raise($case->refresh(), null, 'staff', 'Patient unwell after the scan');
    expect($case->refresh()->state)->toBe(CaseState::AcquisitionComplete);
    act($tech, $case, 'close_case')->assertSessionHas('error', fn ($e) => str_contains($e, 'urgent'));
    expect($case->refresh()->state)->toBe(CaseState::AcquisitionComplete);
});

it('requires an authorized human with a documented assessment to resolve an urgent alert', function () {
    $case = routineReady();
    app(UrgencyService::class)->raise($case, null, 'staff');
    $case->refresh();
    $rad = caseRadiologist($case);

    // Default policy: a physician resolves; neither the technologist nor nursing can.
    act(demoUser('demo-sp', 'technologist'), $case, 'resolve_urgent_alert', ['reason' => 'looks fine'])->assertForbidden();
    act(demoUser('demo-sp', 'nurse'), $case, 'resolve_urgent_alert', ['reason' => 'Assessed at desk (simulated).'])->assertForbidden();
    act($rad, $case, 'resolve_urgent_alert')->assertSessionHas('error'); // reason required
    act($rad, $case, 'resolve_urgent_alert', ['reason' => 'ok'])->assertSessionHas('error'); // assessment first
    expect(app(UrgencyService::class)->isActive($case->refresh()))->toBeTrue();

    // Institutional option: nurse or radiologist — still never the technologist, and still only after an assessment.
    allowNurseUrgentResolution('demo-sp');
    act(demoUser('demo-sp', 'technologist'), $case, 'resolve_urgent_alert', ['reason' => 'looks fine'])->assertForbidden();
    act(demoUser('demo-sp', 'nurse'), $case, 'resolve_urgent_alert')->assertSessionHas('error'); // reason required
    act(demoUser('demo-sp', 'nurse'), $case, 'resolve_urgent_alert', ['reason' => 'ok'])->assertSessionHas('error'); // assessment first
    $u = app(UrgencyService::class);
    $u->assess($case->refresh(), demoUser('demo-sp', 'nurse'), $u->openAlert($case)->id, $case->version, 'Seen at the desk (simulated).', 'Observed (simulated).');
    act(demoUser('demo-sp', 'nurse'), $case, 'resolve_urgent_alert', ['reason' => 'Assessed at desk: no current symptoms; vitals normal (simulated).'])->assertSessionMissing('error');

    expect(app(UrgencyService::class)->isActive($case->refresh()))->toBeFalse();
    expect($case->urgentAlerts()->first()->status)->toBe('RESOLVED');
    // Still on HOLD: resolving urgency is not a clinical clearance; a fresh radiologist decision is required.
    expect($case->state)->toBe(CaseState::Hold);
    act(demoUser('demo-sp', 'technologist'), $case, 'record_acquisition')->assertSessionHas('error');
});

it('does not let a routine radiologist protocol assignment release a CLINICIAN_REVIEW_REQUIRED case (audit 2.1)', function () {
    $case = scenarioCase('demo-us', 'worked_example'); // physician-first, review flags, PROTOCOL_REVIEW
    $p = protocolCode($case->institution_id, 'CT-AP-IV');
    // Even if an assign_protocol decision exists (e.g. from before the flags), it never resolves the exception.
    ClinicianDecision::create(['imaging_case_id' => $case->id, 'case_version' => $case->version, 'decision' => 'assign_protocol',
        'rationale' => 'routine', 'protocol_id' => $p->id, 'reviewer_id' => demoUser('demo-us', 'radiologist')->id]);
    ImagingCase::where('id', $case->id)->update(['state' => CaseState::ProtocolAssigned->value, 'protocol_id' => $p->id]);

    act(demoUser('demo-us', 'technologist'), $case, 'confirm_safety_check')->assertSessionHas('error', fn ($e) => str_contains($e, 'explicit radiologist decision'));
    expect($case->refresh()->state)->toBe(CaseState::ProtocolAssigned);
});

it('rejects a head CT protocol for an abdomen/pelvis order everywhere (audit 2.1)', function () {
    $case = routineAtProtocolReview();
    $head = protocolCode($case->institution_id, 'CT-HEAD-NC');
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => $head->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionHas('error', fn ($e) => str_contains($e, 'Head'));
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);

    // An explicit exception decision cannot authorize it either (at protocol review or after an escalation).
    $esc = scenarioCase('demo-sp', 'worked_example'); // PROTOCOL_REVIEW, review flags
    $rad = demoUser('demo-sp', 'radiologist');
    act($rad, $esc, 'record_decision', ['decision' => 'approve', 'protocol_id' => $head->id, 'reason' => 'x'])->assertSessionHas('error', fn ($e) => str_contains($e, 'Head'));
    act($rad, $esc, 'record_decision', ['decision' => 'modify_protocol', 'protocol_id' => $head->id, 'reason' => 'x'])->assertSessionHas('error', fn ($e) => str_contains($e, 'Head'));
    expect($esc->refresh()->state)->toBe(CaseState::ProtocolReview);

    act(demoUser('demo-sp', 'technologist'), $esc, 'escalate', ['reason' => 'Prior reaction, details unknown'])->assertSessionMissing('error');
    expect($esc->refresh()->state)->toBe(CaseState::Escalated);
    act($rad, $esc, 'record_decision', ['decision' => 'approve', 'protocol_id' => $head->id, 'reason' => 'x'])->assertSessionHas('error', fn ($e) => str_contains($e, 'Head'));
    act($rad, $esc, 'record_decision', ['decision' => 'modify_protocol', 'protocol_id' => $head->id, 'reason' => 'x'])->assertSessionHas('error', fn ($e) => str_contains($e, 'Head'));
    expect($esc->refresh()->state)->toBe(CaseState::Escalated);
});

it('allows a contrast change only through a radiologist modify decision, never a routine selection', function () {
    $case = routineAtProtocolReview();
    $nc = protocolCode($case->institution_id, 'CT-AP-NC');
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => $nc->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionHas('error', fn ($e) => str_contains($e, 'contrast'));

    $esc = scenarioCase('demo-sp', 'worked_example'); // PROTOCOL_REVIEW, review flags
    $rad = demoUser('demo-sp', 'radiologist');
    act($rad, $esc, 'record_decision', ['decision' => 'approve', 'protocol_id' => $nc->id, 'reason' => 'x'])->assertSessionHas('error', fn ($e) => str_contains($e, 'contrast'));
    act($rad, $esc, 'record_decision', ['decision' => 'modify_protocol', 'protocol_id' => $nc->id, 'reason' => 'Simulated: avoid IV contrast'])->assertSessionMissing('error');
    act(demoUser('demo-sp', 'technologist'), $esc, 'acknowledge_decision')->assertSessionMissing('error');
    expect($esc->refresh()->state)->toBe(CaseState::ReadyForAcquisition);
});

// ---------- 2.2 Labs and uncertainty ----------

it('compares eGFR thresholds at full precision and never displays a contradicting value', function () {
    $case = routineAtProtocolReview();
    $age = $case->patient->ageOn();
    $sex = $case->patient->sex;
    // Find a creatinine whose exact eGFR is just below 30 but rounds to 30.0.
    $scr = null;
    for ($x = 2.0; $x < 4.0; $x += 0.0001) {
        $e = Egfr::exact($x, $age, $sex);
        if ($e < 30 && $e >= 29.95) {
            $scr = $x;
            break;
        }
    }
    expect($scr)->not->toBeNull();
    staffFacts(demoUser('demo-sp', 'nurse'), $case, [['key' => 'serum_creatinine', 'value' => round($scr, 4), 'unit' => 'mg/dL', 'observed_on' => now()->subDay()->toDateString()]])->assertSessionMissing('error');

    $r = app(ScreeningEngine::class)->evaluate($case->refresh());
    expect(collect($r['findings'])->pluck('ruleId'))->toContain('renal.egfr_below_threshold');
    expect($r['egfr']['exact'])->toBeLessThan(30)->and($r['egfr']['value'])->toBeLessThan(30.0);
});

it('requires an explicit collection date for a new lab, and keeps date and unit when correcting', function () {
    $case = routineAtProtocolReview();
    $nurse = demoUser('demo-sp', 'nurse');
    $current = app(FactService::class)->current($case)['serum_creatinine'];

    // New measurement (no supersession) without a date -> refused.
    $other = scenarioCase('demo-us', 'routine');
    staffFacts(demoUser('demo-us', 'nurse'), $other, [['key' => 'serum_creatinine', 'value' => '80', 'unit' => 'umol/L']])->assertSessionHas('error', fn ($e) => str_contains($e, 'collection date'));

    // Record in µmol/L, then correct the value only.
    staffFacts($nurse, $case, [['key' => 'serum_creatinine', 'value' => '80', 'unit' => 'umol/L', 'observed_on' => now()->subDays(4)->toDateString(), 'supersedes_id' => $current->id]])->assertSessionMissing('error');
    $first = app(FactService::class)->current($case->refresh())['serum_creatinine'];
    staffFacts($nurse, $case, [['key' => 'serum_creatinine', 'value' => '85', 'supersedes_id' => $first->id, 'note' => 'transcription fix']])->assertSessionMissing('error');
    $fixed = app(FactService::class)->current($case->refresh())['serum_creatinine'];

    expect($fixed->entered_unit)->toBe('umol/L')->and($fixed->entered_value)->toBe('85')
        ->and($fixed->observed_on->toDateString())->toBe(now()->subDays(4)->toDateString())
        ->and(abs((float) $fixed->value - 85 / 88.4))->toBeLessThan(0.000001); // no premature rounding
});

it('routes unknown answers to clinician review when configured, and never to clearance', function () {
    $admin = realAdmin('demo-sp'); // a real (non-demo) institution admin; the shared demo admin is read-only
    $this->actingAs($admin)->put(route('admin.settings'), [
        'nursing_verification_required' => true, 'protocol_assignment_actor' => 'radiologist',
        'physician_review_trigger' => 'specific_flags', 'review_flags' => [],
        'unknown_outcomes' => ['allergy.prior_reaction_unknown' => 'CLINICIAN_REVIEW_REQUIRED'],
    ])->assertSessionHasNoErrors()->assertSessionMissing('error');
    $this->actingAs($admin)->put(route('admin.settings'), [
        'nursing_verification_required' => true, 'protocol_assignment_actor' => 'radiologist',
        'physician_review_trigger' => 'any_flag', 'review_flags' => [], 'unknown_outcomes' => ['allergy.prior_reaction_unknown' => 'SCREENING_COMPLETE'],
    ])->assertSessionHasErrors('unknown_outcomes.allergy.prior_reaction_unknown');

    $case = routineAtProtocolReview();
    staffFacts(demoUser('demo-sp', 'nurse'), $case, [['key' => 'prior_contrast_reaction', 'value' => 'unknown']])->assertSessionMissing('error');
    $r = app(ScreeningEngine::class)->evaluate($case->refresh());
    $f = collect($r['findings'])->firstWhere('ruleId', 'allergy.prior_reaction_unknown');
    expect($f['outcome'])->toBe('CLINICIAN_REVIEW_REQUIRED')->and($f['fromUnknown'])->toBeTrue();

    // "specific_flags" with an empty list still cannot clear an unknown: a routine assignment is refused and nothing
    // progresses until the radiologist records an explicit decision that reviews the finding.
    $tech = demoUser('demo-sp', 'technologist');
    $rad = caseRadiologist($case);
    $iv = protocolCode($case->institution_id, 'CT-AP-IV');
    act($rad, $case, 'select_protocol', ['protocol_id' => $iv->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionHas('error', fn ($e) => str_contains($e, 'Record decision'));
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);

    act($rad, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => $iv->id, 'reason' => 'Simulated: reviewed the unknown prior reaction', 'reviewed_findings' => []])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'allergy.prior_reaction_unknown'));
    act($rad, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => $iv->id, 'reason' => 'Simulated: reviewed the unknown prior reaction'])->assertSessionMissing('error');
    act($tech, $case, 'acknowledge_decision')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);
});

// ---------- 2.3 Fact integrity ----------

it('makes facts of closed cases immutable', function () {
    $case = routineReady();
    $tech = demoUser('demo-sp', 'technologist');
    act($tech, $case, 'record_acquisition')->assertSessionMissing('error');
    act($tech, $case, 'close_case')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::Complete);

    staffFacts(demoUser('demo-sp', 'nurse'), $case, [['key' => 'diabetes', 'value' => 'yes']])->assertForbidden();
    expect(fn () => app(FactService::class)->record($case, null, FactSource::StaffConfirmed, [['key' => 'diabetes', 'value' => 'yes']], null))
        ->toThrow(WorkflowException::class);
});

it('only supersedes the current fact of the same case and key', function () {
    $case = routineAtProtocolReview();
    $nurse = demoUser('demo-sp', 'nurse');
    $facts = app(FactService::class)->current($case);
    $diabetes = $facts['diabetes'];
    $otherCaseFact = CaseFact::where('imaging_case_id', '!=', $case->id)->where('key', 'diabetes')->firstOrFail();

    staffFacts($nurse, $case, [['key' => 'dialysis', 'value' => 'no', 'supersedes_id' => $diabetes->id]])->assertSessionHas('error'); // cross-key
    staffFacts($nurse, $case, [['key' => 'diabetes', 'value' => 'no', 'supersedes_id' => $otherCaseFact->id]])->assertSessionHas('error'); // cross-case
    $historical = $diabetes->supersedes_id; // the patient's original answer, already superseded by the nurse
    expect($historical)->not->toBeNull();
    staffFacts($nurse, $case, [['key' => 'diabetes', 'value' => 'yes', 'supersedes_id' => $historical]])->assertSessionHas('error'); // historical
    expect(app(FactService::class)->current($case->refresh())['diabetes']->id)->toBe($diabetes->id);
});

// ---------- 2.6 Patient urgency ----------

it('raises an urgent alert from the patient button without the chat, the AI or the assistant quota', function () {
    Http::preventStrayRequests();
    $patient = demoUser('demo-sp', 'patient');
    $case = scenarioCase('demo-sp', 'hero');
    RateLimiter::hit('agent-rate:'.$patient->id, 60);
    for ($i = 0; $i < 12; $i++) {
        RateLimiter::hit('agent-rate:'.$patient->id, 60);
    }

    $this->actingAs($patient)->post(route('patient.urgent', $case))->assertSessionHas('success');
    expect(app(UrgencyService::class)->isActive($case->refresh()))->toBeTrue();
    expect($case->urgentAlerts()->first()->source)->toBe('patient_button');
    $this->actingAs($patient)->get(route('patient.case', $case))->assertInertia(fn ($p) => $p->where('urgent', true)->has('urgentAlert'));
    // Staff see it at the top of the worklist.
    $this->actingAs(demoUser('demo-sp', 'nurse'))->get(route('worklist'))->assertOk();

    // A patient cannot raise alerts on someone else's case.
    $this->actingAs($patient)->post(route('patient.urgent', scenarioCase('demo-us', 'hero')))->assertForbidden();
});

it('tells past symptoms from current ones in chat, and handles current ones even past the quota', function () {
    expect(UrgencyService::classify('I had trouble breathing after a CT dye about ten years ago'))->toBe('past');
    expect(UrgencyService::classify('I have chest pain right now'))->toBe('current');
    expect(UrgencyService::classify('my throat is closing'))->toBe('current'); // ambiguous -> treated as current
    expect(UrgencyService::classify('I had hives after a CT'))->toBeNull();

    $patient = demoUser('demo-sp', 'patient');
    $case = scenarioCase('demo-sp', 'hero');
    $this->actingAs($patient)->postJson(route('agent.start', $case), ['message' => 'I had trouble breathing after a CT dye ten years ago'])->assertOk();
    expect(app(UrgencyService::class)->isActive($case->refresh()))->toBeFalse();

    for ($i = 0; $i < 12; $i++) {
        RateLimiter::hit('agent-rate:'.$patient->id, 60);
    }
    $this->actingAs($patient)->postJson(route('agent.start', $case), ['message' => 'what should I wear?'])->assertStatus(429);
    $state = $this->actingAs($patient)->postJson(route('agent.start', $case), ['message' => 'I can\'t breathe now'])->assertOk()->json();
    expect($state['final']['urgent'])->toBeTrue();
    expect(app(UrgencyService::class)->isActive($case->refresh()))->toBeTrue();
});

// ---------- 2.8 Patient evidence labeling ----------

it('labels unreviewed patient preparation content as draft, never as approved', function () {
    $this->actingAs(demoUser('demo-sp', 'patient'))->get(route('patient.case', scenarioCase('demo-sp', 'hero')))
        // Sprint 5: public sources moved to "Learn more", each still carrying its real editorial status.
        ->assertInertia(fn ($p) => $p->where('learnMore', fn ($cards) => collect($cards)->isNotEmpty() && collect($cards)->every(fn ($c) => $c['status'] !== 'REVIEWED')));
});
