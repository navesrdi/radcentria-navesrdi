<?php

use App\Domain\Passport\PassportService;
use App\Domain\Demo\ScenarioFactory;
use App\Models\ImagingCase;
use App\Models\Protocol;

beforeEach(fn () => seedDemo());

/** F/L — cross-patient, cross-tenant, guessed IDs, bypassing the doctor. */
it('denies cross-tenant staff access without leaking details (F/L)', function () {
    $usNurse = demoUser('demo-us', 'nurse');
    $spCase = scenarioCase('demo-sp', 'worked_example');

    $this->actingAs($usNurse)->get(route('cases.show', $spCase))->assertForbidden();
    act($usNurse, $spCase, 'start_nursing_review')->assertForbidden();
    staffFacts($usNurse, $spCase, [['key' => 'diabetes', 'value' => 'yes']])->assertForbidden();
});

it('denies a patient access to another patient\'s case and to staff pages (F/L)', function () {
    $spPatient = demoUser('demo-sp', 'patient');
    $other = scenarioCase('demo-us', 'hero');

    $this->actingAs($spPatient)->get(route('patient.case', $other))->assertForbidden();
    patientAnswers($spPatient, $other, [['key' => 'diabetes', 'value' => 'no']])->assertForbidden();
    $this->actingAs($spPatient)->get(route('cases.show', $other))->assertForbidden();
    $this->actingAs($spPatient)->get(route('worklist'))->assertForbidden();
});

it('returns 404 for guessed case ids (F/L)', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->get('/cases/999999')->assertNotFound();
});

it('gives admins no clinical record access (F/L)', function () {
    $admin = demoUser('demo-sp', 'admin');
    $this->actingAs($admin)->get(route('cases.show', scenarioCase('demo-sp', 'hero')))->assertForbidden();
    $this->actingAs($admin)->get(route('admin.index'))->assertOk();
});

it('does not let a technologist bypass the radiologist (F/L)', function () {
    $case = scenarioCase('demo-sp', 'worked_example'); // PROTOCOL_REVIEW with review flags, in the radiologist's queue
    $tech = demoUser('demo-sp', 'technologist');
    $protocolId = Protocol::where('institution_id', $case->institution_id)->where('code', 'CT-AP-IV')->value('id');

    // At protocol review: the technologist cannot authorize a protocol, decide, confirm or acquire.
    act($tech, $case, 'select_protocol', ['protocol_id' => $protocolId, 'reason' => 'skip'])->assertForbidden();
    act($tech, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => $protocolId, 'reason' => 'skip'])->assertForbidden();
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error');
    act($tech, $case, 'acknowledge_decision')->assertSessionHas('error');
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');
    expect($case->refresh()->state->value)->toBe('PROTOCOL_REVIEW')->and($case->protocol_id)->toBeNull();

    // After escalating a concern: still only the radiologist can decide.
    act($tech, $case, 'escalate', ['reason' => 'Prior reaction, details unknown'])->assertSessionMissing('error');
    act($tech, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => $protocolId, 'reason' => 'skip'])->assertForbidden();
    act($tech, $case, 'acknowledge_decision')->assertSessionHas('error');
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');
    expect($case->refresh()->state->value)->toBe('ESCALATED');
});

it('does not let a patient edit answers after submission or touch staff-only items (F/L)', function () {
    $case = scenarioCase('demo-sp', 'hero');
    $patient = demoUser('demo-sp', 'patient');
    patientAnswers($patient, $case, [['key' => 'serum_creatinine', 'value' => '0.5']])->assertStatus(422);
    patientAnswers($patient, $case, ScenarioFactory::heroAnswers('F'));
    act($patient, $case, 'submit_intake');
    patientAnswers($patient, $case, [['key' => 'prior_contrast_reaction', 'value' => 'no']])->assertSessionHas('error');
});

/** G — passport validity. */
it('redeems a passport only once, for an authorized staff member of the same institution (G)', function () {
    $case = scenarioCase('demo-sp', 'hero');
    $patient = demoUser('demo-sp', 'patient');
    patientAnswers($patient, $case, ScenarioFactory::heroAnswers('F'));
    act($patient, $case, 'submit_intake');

    $issued = app(PassportService::class)->issue($case->refresh(), $patient);
    $nurse = demoUser('demo-sp', 'nurse');
    $usNurse = demoUser('demo-us', 'nurse');

    // Without a staff session: nothing is revealed.
    auth()->logout();
    $this->get(route('passport.open', $issued['token']))->assertOk()
        ->assertInertia(fn ($p) => $p->component('passport-signin')->missing('case'))
        ->assertHeader('Referrer-Policy', 'no-referrer');

    // A patient session cannot redeem.
    $this->actingAs($patient)->get(route('passport.open', $issued['token']))->assertInertia(fn ($p) => $p->component('passport-signin'));

    // Cross-tenant staff: generic denial.
    $this->actingAs($usNurse)->post(route('passport.redeem'), ['code' => $issued['code']])->assertSessionHas('error');

    // Manual fallback works for the authorized nurse and starts nursing review.
    $this->actingAs($nurse)->post(route('passport.redeem'), ['code' => strtolower($issued['code'])])
        ->assertRedirect(route('cases.show', $case));
    expect($case->refresh()->state->value)->toBe('NURSING_REVIEW');

    // Replay is denied (the token was consumed by the code redemption above).
    $this->actingAs($nurse)->post(route('passport.redeem'), ['token' => $issued['token']])->assertSessionHas('error');
});

it('denies expired, revoked and invalid passports (G)', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $nurse = demoUser('demo-sp', 'nurse');

    $expired = app(PassportService::class)->issue($case, null);
    $expired['model']->update(['expires_at' => now()->subMinute()]);
    $this->actingAs($nurse)->post(route('passport.redeem'), ['code' => $expired['code']])->assertSessionHas('error');

    $revoked = app(PassportService::class)->issue($case, null);
    app(PassportService::class)->revoke($case, $nurse);
    $this->actingAs($nurse)->post(route('passport.redeem'), ['code' => $revoked['code']])->assertSessionHas('error');

    $this->actingAs($nurse)->post(route('passport.redeem'), ['code' => 'RC-AAAAA-BBBBB'])->assertSessionHas('error');
    expect(ImagingCase::find($case->id)->state->value)->toBe('INTAKE_SUBMITTED');
});

it('stores only token hashes, never plaintext (G)', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $issued = app(PassportService::class)->issue($case, null);
    $row = \DB::table('qr_tokens')->where('id', $issued['model']->id)->first();
    expect(json_encode($row))->not->toContain($issued['token'])->not->toContain($issued['code']);
});
