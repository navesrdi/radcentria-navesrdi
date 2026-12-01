<?php

use App\Domain\Agent\OutputGuard;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Mri\MriSafetyService;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\WorkflowException;
use App\Models\AuditEvent;
use App\Models\ClinicianDecision;
use App\Models\Escalation;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\MriImplant;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(fn () => seedDemo());

function mriCase(): ImagingCase
{
    return scenarioCase('demo-sp', 'mri_example'); // MRI brain, implant reported, INTAKE_SUBMITTED
}

function mriIds(ImagingCase $case): array
{
    return collect(app(ScreeningEngine::class)->evaluate($case->refresh())['findings'])->pluck('ruleId')->all();
}

function mriAdd(ImagingCase $case, array $data, string $role = 'nurse'): MriImplant
{
    return app(MriSafetyService::class)->add($case->refresh(), demoUser('demo-sp', $role), $data, $case->version);
}

/** A complete, exact, documented MR Conditional record (synthetic device). */
function mriComplete(array $over = []): array
{
    return $over + ['category' => 'neurostimulator', 'manufacturer' => 'Synthetic Neuro Inc.', 'model' => 'SN-200 (synthetic)', 'match_type' => 'exact',
        'recorded_status' => 'MR_CONDITIONAL', 'conditions' => 'As transcribed from the (synthetic) labeling.', 'local_scanner' => '1.5 T (synthetic)',
        'documentation' => [['title' => 'Synthetic labeling document', 'kind' => 'manufacturer_labeling', 'accessedOn' => '2026-12-01']]];
}

it('uses the MRI rule set (never the CT one) and blocks while a reported implant is not recorded', function () {
    $case = mriCase();
    $r = app(ScreeningEngine::class)->evaluate($case);
    expect($r['ruleset']['id'])->toBe('mri-safety')
        ->and(collect($r['findings'])->pluck('ruleId'))->toContain('mri.implant_not_recorded')
        ->and(collect($r['findings'])->pluck('ruleId'))->not->toContain('scope.exam'); // no CT OUT_OF_SCOPE
    expect(app(ClinicalGuard::class)->progressionBlockers($case))->not->toBe([]);
});

it('treats an implant the patient is unsure about as pending, never as "no implant"', function () {
    $case = mriCase();
    app(FactService::class)->record($case, demoUser('demo-sp', 'nurse'), FactSource::StaffConfirmed, [['key' => 'mr_implant', 'value' => 'unknown']], null);
    expect(mriIds($case))->toContain('mri.implant_not_recorded');
});

it('never accepts a generic description or missing documentation as identification', function () {
    $case = mriCase();
    mriAdd($case, ['category' => 'neurostimulator', 'patient_description' => 'stimulator in the back', 'match_type' => 'generic', 'manufacturer' => 'Some brand']);
    expect(mriIds($case))->toContain('mri.implant_unidentified');

    $i = MriImplant::where('imaging_case_id', $case->id)->where('status', 'active')->first();
    app(MriSafetyService::class)->revise($case->refresh(), $i, demoUser('demo-sp', 'nurse'), mriComplete(['documentation' => []]), $case->version);
    expect(mriIds($case))->toContain('mri.status_undocumented');
});

it('evaluates multiple implants one by one', function () {
    $case = mriCase();
    mriAdd($case, mriComplete());
    mriAdd($case, ['category' => 'orthopedic', 'patient_description' => 'knee screws']);
    $f = collect(app(ScreeningEngine::class)->evaluate($case->refresh())['findings']);
    expect($f->pluck('key'))->toContain('mri.verification_pending#1')->toContain('mri.implant_unidentified#2');
    expect(collect(app(ClinicalGuard::class)->exceptionBlockers($case))->filter(fn ($b) => str_contains($b, '[mri.'))->count())->toBe(2);
});

it('blocks on conflicting information and on MR Unsafe in a way no decision can resolve', function () {
    $case = mriCase();
    mriAdd($case, mriComplete(['conflict' => true, 'conflict_note' => 'Card and operative note name different models']));
    expect(mriIds($case))->toContain('mri.conflict');
    expect(fn () => app(MriSafetyService::class)->verify($case->refresh(), MriImplant::where('imaging_case_id', $case->id)->first(), demoUser('demo-sp', 'radiologist'), 'ok', $case->version))
        ->toThrow(WorkflowException::class);

    $case2 = scenarioCase('demo-us', 'mri_example');
    app(MriSafetyService::class)->add($case2, demoUser('demo-us', 'nurse'), mriComplete(['recorded_status' => 'MR_UNSAFE']), $case2->version);
    $f = collect(app(ScreeningEngine::class)->evaluate($case2->refresh())['findings'])->firstWhere('ruleId', 'mri.mr_unsafe');
    expect($f['resolution'])->toBe('blocked');
});

it('only lets an authorized professional verify a complete record, and resets verification after any change', function () {
    $case = mriCase();
    $i = mriAdd($case, mriComplete());
    expect(fn () => app(MriSafetyService::class)->verify($case->refresh(), $i, demoUser('demo-sp', 'nurse'), 'checked', $case->version))
        ->toThrow(HttpException::class);
    // R09: without the reviewer's attestation that the conditions match the local scanner, verification is refused.
    expect(fn () => app(MriSafetyService::class)->verify($case->refresh(), $i, demoUser('demo-sp', 'radiologist'), 'Looked at it.', $case->version))
        ->toThrow(WorkflowException::class);
    $v = app(MriSafetyService::class)->verify($case->refresh(), $i, demoUser('demo-sp', 'radiologist'), 'Checked synthetic labeling against local scanner.', $case->version, true);
    expect($v->verification)->toBe('VERIFIED')->and(mriIds($case))->toContain('mri.conditional_review')->not->toContain('mri.verification_pending');

    // Change after review: a new revision, not verified.
    app(MriSafetyService::class)->revise($case->refresh(), $v, demoUser('demo-sp', 'nurse'), mriComplete(['local_scanner' => '3 T (synthetic)']), $case->version);
    $cur = MriImplant::where('imaging_case_id', $case->id)->where('status', 'active')->first();
    expect($cur->revision)->toBe(2)->and($cur->verification)->toBe('UNVERIFIED')->and(mriIds($case))->toContain('mri.verification_pending');
});

it('runs the full MRI scenario: pre-screening → nurse → pending → Navigator → referral → human verification, never auto-clearing', function () {
    // 1–2. A fresh MRI sandbox: the patient pre-screens and reports an implant.
    $this->post(route('demo.sandbox'), ['institution_id' => Institution::where('slug', 'demo-sp')->value('id'), 'scenario' => 'mri'])->assertRedirect();
    $case = ImagingCase::where('scenario', 'sandbox_mri')->latest('id')->firstOrFail();
    expect($case->modality)->toBe('MR');
    $this->get(route('patient.case', $case))->assertInertia(fn ($p) => $p->where('questions.0.key', 'mr_implant'));
    patientAnswers(auth()->user(), $case, ScenarioFactory::mriAnswers($case->patient->sex))->assertSessionMissing('error');
    $this->post(route('cases.action', [$case, 'submit_intake']), ['version' => $case->refresh()->version])->assertSessionMissing('error');

    // 3. Nurse verifies the patient's answers.
    $nurse = User::where('sandbox_key', $case->sandbox_key)->where('role', 'nurse')->firstOrFail();
    act($nurse, $case, 'start_nursing_review')->assertSessionMissing('error');
    $items = collect(ScenarioFactory::mriAnswers($case->patient->sex))->map(fn ($a) => $a + ['note' => 'Confirmed with patient'])->all();
    staffFacts($nurse, $case, $items)->assertSessionMissing('error');
    act($nurse, $case, 'complete_nursing_review')->assertSessionMissing('error');

    // 4–5. The engine reports the pending safety item; nothing progresses.
    expect(mriIds($case))->toContain('mri.implant_not_recorded');
    act(User::where('sandbox_key', $case->sandbox_key)->where('role', 'technologist')->firstOrFail(), $case, 'confirm_safety_check')->assertSessionHas('error');

    // 6. Marie (offline) explains the pending item without clearing.
    $this->actingAs($nurse);
    $state = $this->postJson(route('agent.start', $case), ['message' => 'What is pending for this MRI?'])->assertOk()->json();
    expect($state['final']['deterministic']['blockers'])->not->toBe([])
        ->and(OutputGuard::violations([$state['final']['answer']], true))->toBe([]);

    // 7–8. The nurse records the implant with its documentation in the Navigator.
    $this->actingAs($nurse)->get(route('mri.show', $case))->assertOk()->assertInertia(fn ($p) => $p->component('staff/mri-safety')
        ->where('canVerify', false)->where('sources', fn ($s) => collect($s)->pluck('id')->contains('mrisafety-the-list')));
    $this->post(route('mri.store', $case), mriComplete() + ['version' => $case->refresh()->version])->assertSessionMissing('error');

    // 9. Referral to the MR safety team.
    $this->post(route('cases.action', [$case, 'refer_mr_safety']), ['version' => $case->refresh()->version, 'reason' => 'Please verify the stimulator labeling (synthetic).'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::Escalated)
        ->and(Escalation::where('imaging_case_id', $case->id)->latest('id')->first()->kind)->toBe('mr_safety');

    // 10. Human verification recorded; a radiologist "approve" alone never clears verification items.
    $rad = User::where('sandbox_key', $case->sandbox_key)->where('role', 'radiologist')->firstOrFail();
    $implant = MriImplant::where('imaging_case_id', $case->id)->where('status', 'active')->first();
    $this->actingAs($rad)->post(route('mri.verify', [$case, $implant]), ['version' => $case->refresh()->version, 'note' => 'Verified against synthetic labeling.', 'conditions_checked' => true])->assertSessionMissing('error');
    expect(AuditEvent::where('imaging_case_id', $case->id)->where('event_type', 'mri.implant_verified')->exists())->toBeTrue();
    expect(mriIds($case))->toContain('mri.conditional_review');
    // No MR protocol is approved in the demo: acquisition can never be simulated for MR.
    expect(app(ClinicalGuard::class)->protocolBlocker($case->refresh()))->not->toBeNull();
});

it('does not let a radiologist decision (as for CT out of scope) resolve MR verification items', function () {
    $case = mriCase();
    mriAdd($case, ['category' => 'neurostimulator', 'patient_description' => 'stimulator']);
    $f = collect(app(ScreeningEngine::class)->evaluate($case->refresh())['findings'])->firstWhere('ruleId', 'mri.implant_unidentified');
    $fakeDecision = new ClinicianDecision(['decision' => 'approve', 'reviewed_findings' => [$f['key']]]);
    expect(app(ClinicalGuard::class)->decisionCovers($fakeDecision, $f, $case))->toBeFalse();
});

it('keeps the gadolinium module experimental: every gadolinium order needs a radiologist decision', function () {
    $case = mriCase();
    ImagingCase::where('id', $case->id)->update(['contrast' => 'iv_gadolinium', 'exam_code' => 'MR-BRAIN-GAD']);
    expect(mriIds($case))->toContain('gbca.experimental');
});
