<?php

use App\Domain\Cases\FactService;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Models\AuditEvent;
use App\Models\CaseFact;
use App\Models\Protocol;

beforeEach(fn () => seedDemo());

function heroProtocol(int $institutionId, string $code = 'CT-AP-IV'): Protocol
{
    return Protocol::where('institution_id', $institutionId)->where('code', $code)->firstOrFail();
}

/** A — Hero journey, standing-protocol preset. */
it('runs the hero journey end to end with provenance, escalation, decision and audit (A)', function () {
    $case = scenarioCase('demo-sp', 'hero');
    $patient = demoUser('demo-sp', 'patient');
    $nurse = demoUser('demo-sp', 'nurse');
    $tech = demoUser('demo-sp', 'technologist');
    $rad = demoUser('demo-sp', 'radiologist');

    // Patient: answers, including a prior reaction with incomplete details; submits.
    patientAnswers($patient, $case, ScenarioFactory::heroAnswers('F'))->assertSessionMissing('error');
    act($patient, $case, 'submit_intake')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::IntakeSubmitted);
    expect($case->qrTokens()->count())->toBe(1);

    // Nurse cannot complete before validating patient-reported safety items.
    act($nurse, $case, 'start_nursing_review')->assertSessionMissing('error');
    act($nurse, $case, 'complete_nursing_review')->assertSessionHas('error');

    // Nurse confirms everything, preserving uncertainty (severity unknown), and adds a lab.
    $current = app(FactService::class)->current($case->refresh());
    $items = collect($current)->map(fn ($f) => ['key' => $f->key, 'value' => $f->value, 'supersedes_id' => $f->id, 'note' => 'Confirmed with patient'])->values()->all();
    $items[] = ['key' => 'prior_reaction_severity', 'value' => 'unknown', 'note' => 'Patient unsure'];
    $items[] = ['key' => 'serum_creatinine', 'value' => '0.9', 'unit' => 'mg/dL', 'observed_on' => now()->subDays(5)->toDateString(), 'note' => 'Synthetic lab'];
    staffFacts($nurse, $case, $items)->assertSessionMissing('error');

    // Original patient answer preserved.
    $original = CaseFact::where('imaging_case_id', $case->id)->where('key', 'prior_contrast_reaction')->where('source_type', 'patient_reported')->first();
    expect($original)->not->toBeNull()->and($original->value)->toBe('yes');
    expect(CaseFact::where('supersedes_id', $original->id)->where('source_type', 'staff_confirmed')->exists())->toBeTrue();

    act($nurse, $case, 'complete_nursing_review')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);

    // Technologist selects the standing protocol; the safety check is blocked by the flags.
    act($tech, $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id])->assertSessionMissing('error');
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolAssigned);

    $screen = app(ScreeningEngine::class)->evaluate($case);
    expect($screen['status']->value)->toBe('CLINICIAN_REVIEW_REQUIRED');
    expect(collect($screen['findings'])->pluck('ruleId'))->toContain('allergy.prior_reaction', 'allergy.details_incomplete');

    // Escalation requires a reason; then goes to the radiologist.
    act($tech, $case, 'escalate', ['reason' => ''])->assertSessionHas('error');
    act($tech, $case, 'escalate', ['reason' => 'Prior reaction, details unknown', 'question' => 'Proceed?'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::Escalated);
    expect($case->escalations()->first()->snapshot['screening']['status'])->toBe('CLINICIAN_REVIEW_REQUIRED');

    // The technologist cannot decide; the radiologist must give a rationale.
    act($tech, $case, 'record_decision', ['decision' => 'approve', 'reason' => 'x'])->assertForbidden();
    act($rad, $case, 'record_decision', ['decision' => 'approve'])->assertSessionHas('error');
    act($rad, $case, 'record_decision', [
        'decision' => 'modify_protocol',
        'protocol_id' => heroProtocol($case->institution_id, 'CT-AP-NC')->id,
        'reason' => 'Simulated: proceed without IV contrast given unclear prior reaction.',
        'evidence_ids' => ['acr-contrast-allergic-like', 'made-up-source'],
    ])->assertSessionMissing('error');

    $case->refresh();
    expect($case->state)->toBe(CaseState::DecisionRecorded);
    expect($case->protocol->code)->toBe('CT-AP-NC');
    $decision = $case->decisions()->first();
    expect($decision->evidence_ids)->toBe(['acr-contrast-allergic-like']); // unknown source dropped
    expect($case->escalations()->first()->status)->toBe('ANSWERED');

    // Decision returns to the technologist; the step closes.
    act($tech, $case, 'acknowledge_decision')->assertSessionMissing('error');
    act($tech, $case, 'record_acquisition', ['note' => 'Simulated'])->assertSessionMissing('error');
    act($tech, $case, 'close_case')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::Complete);

    // Audit trail without medical payload.
    $types = AuditEvent::where('imaging_case_id', $case->id)->pluck('event_type');
    expect($types)->toContain('workflow.submit_intake', 'workflow.escalate', 'workflow.record_decision', 'workflow.acknowledge_decision', 'facts.recorded', 'passport.issued');
    $json = AuditEvent::where('imaging_case_id', $case->id)->get()->toJson();
    expect($json)->not->toContain('hives')->not->toContain('0.9');
});

/** B — Routine case: no flags -> SCREENING_COMPLETE; protocol still follows the preset. */
it('clears a routine case and still follows the preset (B)', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $nurse = demoUser('demo-sp', 'nurse');
    $tech = demoUser('demo-sp', 'technologist');
    $rad = demoUser('demo-sp', 'radiologist');

    expect(app(ScreeningEngine::class)->evaluate($case)['status']->value)->toBe('SCREENING_COMPLETE');

    act($nurse, $case, 'start_nursing_review');
    $items = collect(app(FactService::class)->current($case->refresh()))
        ->map(fn ($f) => ['key' => $f->key, 'value' => $f->value, 'supersedes_id' => $f->id])->values()->all();
    staffFacts($nurse, $case, $items)->assertSessionMissing('error');
    act($nurse, $case, 'complete_nursing_review')->assertSessionMissing('error');

    // Standing preset: the radiologist is NOT the protocol actor here.
    act($rad, $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id])->assertForbidden();
    act($tech, $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id])->assertSessionMissing('error');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);
});

/** C — Missing/stale labs or ambiguous renal history -> INFORMATION_REQUIRED. */
it('requires information for stale labs and ambiguous renal history (C)', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $nurse = demoUser('demo-sp', 'nurse');
    act($nurse, $case, 'start_nursing_review');

    // Diabetes (renal risk factor) without any creatinine -> information required.
    staffFacts($nurse, $case, [['key' => 'diabetes', 'value' => 'yes', 'note' => 'Corrected: patient on insulin']])->assertSessionMissing('error');
    $r = app(ScreeningEngine::class)->evaluate($case->refresh());
    expect($r['status']->value)->toBe('INFORMATION_REQUIRED')->and($r['egfr']['status'])->toBe('missing');

    // A stale creatinine is still not enough.
    staffFacts($nurse, $case, [['key' => 'serum_creatinine', 'value' => '1.0', 'unit' => 'mg/dL', 'observed_on' => now()->subDays(200)->toDateString()]]);
    $r = app(ScreeningEngine::class)->evaluate($case->refresh());
    expect($r['status']->value)->toBe('INFORMATION_REQUIRED')->and($r['egfr']['status'])->toBe('stale');

    // Ambiguous renal history.
    staffFacts($nurse, $case, [['key' => 'kidney_disease', 'value' => 'unknown']]);
    $ids = collect(app(ScreeningEngine::class)->evaluate($case->refresh())['findings'])->pluck('ruleId');
    expect($ids)->toContain('renal.unknown_history');

    // A recent creatinine in µmol/L resolves the renal information need.
    staffFacts($nurse, $case, [['key' => 'serum_creatinine', 'value' => '80', 'unit' => 'umol/L', 'observed_on' => now()->subDays(3)->toDateString()]]);
    $r = app(ScreeningEngine::class)->evaluate($case->refresh());
    expect($r['egfr']['status'])->toBe('ok')->and($r['status']->value)->toBe('SCREENING_COMPLETE');
});

/** D — New safety fact after a decision -> decision stale, case on HOLD. */
it('marks the decision stale and holds the case when safety facts change (D)', function () {
    $case = scenarioCase('demo-sp', 'worked_example'); // ESCALATED
    $rad = demoUser('demo-sp', 'radiologist');
    $nurse = demoUser('demo-sp', 'nurse');
    $tech = demoUser('demo-sp', 'technologist');

    act($rad, $case, 'record_decision', ['decision' => 'approve', 'reason' => 'Simulated approval'])->assertSessionMissing('error');
    act($tech, $case, 'acknowledge_decision')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);

    staffFacts($nurse, $case, [['key' => 'metformin', 'value' => 'yes', 'note' => 'New info from patient']])->assertSessionMissing('error');
    $case->refresh();
    expect($case->state)->toBe(CaseState::Hold);
    expect($case->decisions()->latest('id')->first()->is_stale)->toBeTrue();

    // Acquisition is blocked; a fresh radiologist decision is needed.
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');
    act($rad, $case, 'record_decision', ['decision' => 'approve', 'reason' => 'Re-reviewed'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::DecisionRecorded);
});

/** E — Same inputs under both presets -> correct next role; gates intact. */
it('routes the same scenario differently under each preset (E)', function () {
    $sp = scenarioCase('demo-sp', 'worked_example');
    $us = scenarioCase('demo-us', 'worked_example');

    expect($sp->state)->toBe(CaseState::Escalated);      // standing: technologist protocolled, escalated
    expect($us->state)->toBe(CaseState::ProtocolReview); // physician-first: radiologist protocols

    $usTech = demoUser('demo-us', 'technologist');
    $usRad = demoUser('demo-us', 'radiologist');
    $p = heroProtocol($us->institution_id);

    act($usTech, $us, 'select_protocol', ['protocol_id' => $p->id])->assertForbidden();
    // A routine assignment must not stand in for the exception decision (audit 2.1).
    act($usRad, $us, 'select_protocol', ['protocol_id' => $p->id, 'reason' => 'Simulated: reviewed prior reaction'])->assertSessionHas('error');
    expect($us->refresh()->state)->toBe(CaseState::ProtocolReview);

    // The radiologist records an explicit decision instead; the technologist acknowledges it, then the check passes.
    act($usRad, $us, 'record_decision', ['decision' => 'approve', 'protocol_id' => $p->id, 'reason' => 'Simulated: reviewed prior reaction'])->assertSessionMissing('error');
    expect($us->refresh()->state)->toBe(CaseState::DecisionRecorded);
    act($usTech, $us, 'acknowledge_decision')->assertSessionMissing('error');
    expect($us->refresh()->state)->toBe(CaseState::ReadyForAcquisition);
});

it('lets an admin toggle change routing without bypassing safety gates (E)', function () {
    config(['radcentria.demo_mode' => false]); // a real institution admin (the shared demo admin is read-only)
    $admin = demoUser('demo-sp', 'admin');
    $this->actingAs($admin)->put(route('admin.settings'), [
        'nursing_verification_required' => false,
        'protocol_assignment_actor' => 'radiologist',
        'physician_review_trigger' => 'any_flag',
        'review_flags' => [],
    ])->assertSessionMissing('error');

    $case = scenarioCase('demo-sp', 'hero');
    $patient = demoUser('demo-sp', 'patient');
    patientAnswers($patient, $case, ScenarioFactory::heroAnswers('F'));
    act($patient, $case, 'submit_intake')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview); // nursing skipped by toggle

    act(demoUser('demo-sp', 'technologist'), $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id])->assertForbidden();
});

it('rejects stale versions (optimistic locking)', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->post(route('cases.action', [$case, 'start_nursing_review']), ['version' => $case->version - 1])
        ->assertSessionHas('error');
    expect($case->refresh()->state)->toBe(CaseState::IntakeSubmitted);
});

it('never accepts client-submitted state strings', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->post(route('cases.action', [$case, 'COMPLETE']), ['version' => $case->version])->assertNotFound();
    $this->actingAs($nurse)->post(route('cases.action', [$case, 'set_state']), ['version' => $case->version, 'state' => 'COMPLETE'])
        ->assertSessionHas('error');
    expect($case->refresh()->state)->toBe(CaseState::IntakeSubmitted);
});

it('keeps facts append-only at the model level', function () {
    $fact = CaseFact::first();
    expect(fn () => $fact->update(['value' => 'tampered']))->toThrow(LogicException::class);
    expect(fn () => $fact->delete())->toThrow(LogicException::class);
});
