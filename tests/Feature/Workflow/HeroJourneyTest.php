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

/** A — Hero journey, radiologist-led: the technologist raises the exception, the radiologist decides. */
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

    // The technologist never selects the protocol; a routine radiologist assignment cannot stand in for the
    // exception decision the flags require, and nothing can be confirmed or acquired before authorization.
    act($tech, $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id])->assertForbidden();
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id, 'reason' => 'Routine assignment (synthetic).'])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'Record decision'));
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error');
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview)->and($case->protocol_id)->toBeNull();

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

/** B — Routine case: no flags -> SCREENING_COMPLETE; the radiologist still authorizes the protocol. */
it('clears a routine case and still needs the radiologist to authorize the protocol (B)', function () {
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

    // Radiologist-led: the technologist can neither select the protocol nor confirm / acquire before authorization.
    act($tech, $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id])->assertForbidden();
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error');
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);

    // The radiologist authorizes with a rationale (required), then the technologist confirms the safety check.
    act($rad, $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id])->assertSessionHas('error');
    act($rad, $case, 'select_protocol', ['protocol_id' => heroProtocol($case->institution_id)->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolAssigned)
        ->and($case->decisions()->latest('id')->first()->reviewer_id)->toBe($rad->id);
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
    $case = scenarioCase('demo-sp', 'worked_example'); // PROTOCOL_REVIEW, in the radiologist's queue
    $rad = demoUser('demo-sp', 'radiologist');
    $nurse = demoUser('demo-sp', 'nurse');
    $tech = demoUser('demo-sp', 'technologist');

    act($rad, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => heroProtocol($case->institution_id)->id, 'reason' => 'Simulated approval'])->assertSessionMissing('error');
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

/** E — Same inputs in every institution -> same next role (radiologist-led); gates intact. */
it('routes the same scenario identically in every institution (radiologist-led) (E)', function () {
    foreach (['demo-us', 'demo-sp'] as $slug) {
        $case = scenarioCase($slug, 'worked_example');
        expect($case->state)->toBe(CaseState::ProtocolReview); // in the radiologist's queue everywhere

        $tech = demoUser($slug, 'technologist');
        $rad = demoUser($slug, 'radiologist');
        $p = heroProtocol($case->institution_id);

        act($tech, $case, 'select_protocol', ['protocol_id' => $p->id])->assertForbidden();
        act($tech, $case, 'confirm_safety_check')->assertSessionHas('error');
        // A routine assignment must not stand in for the exception decision (audit 2.1).
        act($rad, $case, 'select_protocol', ['protocol_id' => $p->id, 'reason' => 'Simulated: reviewed prior reaction'])->assertSessionHas('error');
        expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);

        // The radiologist records an explicit decision instead; the technologist acknowledges it, then the check passes.
        act($rad, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => $p->id, 'reason' => 'Simulated: reviewed prior reaction'])->assertSessionMissing('error');
        expect($case->refresh()->state)->toBe(CaseState::DecisionRecorded);
        act($tech, $case, 'acknowledge_decision')->assertSessionMissing('error');
        expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);
    }
});

it('forbids technologist protocol selection even when a pinned snapshot or the settings name the technologist', function () {
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview);

    // Legacy data: a case pinned under the old standing-protocol rules, and institution settings naming the technologist.
    $snap = is_array($case->policy_snapshot) ? $case->policy_snapshot : ['settings' => []];
    $snap['preset'] = 'standing_protocol';
    $snap['settings']['protocol_assignment_actor'] = 'technologist';
    $case->forceFill(['policy_snapshot' => $snap])->saveQuietly();
    $case->institution->forceFill(['settings' => array_merge($case->institution->settings ?? [], ['protocol_assignment_actor' => 'technologist'])])->saveQuietly();

    $tech = demoUser('demo-sp', 'technologist');
    $p = heroProtocol($case->institution_id);
    act($tech, $case, 'select_protocol', ['protocol_id' => $p->id])->assertForbidden();
    act($tech, $case, 'select_protocol', ['protocol_id' => $p->id, 'reason' => 'Standing order'])->assertForbidden();
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview)->and($case->protocol_id)->toBeNull();

    // The radiologist authorizes; only then the technologist confirms the safety check.
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => $p->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionMissing('error');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);

    // Admins cannot configure the technologist as protocol actor either.
    $this->actingAs(realAdmin('demo-sp'))->put(route('admin.settings'), [
        'nursing_verification_required' => true,
        'protocol_assignment_actor' => 'technologist',
        'physician_review_trigger' => 'any_flag',
        'review_flags' => [],
    ])->assertSessionHasErrors('protocol_assignment_actor');
});

it('lets an admin toggle change routing without bypassing safety gates (E)', function () {
    $admin = realAdmin('demo-sp'); // a real (non-demo) institution admin; the shared demo admin is read-only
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
