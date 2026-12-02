<?php

use App\Domain\Demo\ScenarioFactory;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\DecisionType;
use App\Models\ClinicianDecision;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Protocol;

/*
 * Final sprint, block 1: safety verification and acquisition require a CURRENT radiologist authorization (patient,
 * current protocol, current order revision, current safety facts, pinned policy). Legacy cases without one cannot
 * progress; the technologist escalates and the radiologist reviews; history is kept.
 */

beforeEach(fn () => seedDemo());

function raCase(): ImagingCase
{
    return app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
}

function raProtocol(ImagingCase $case, string $code = 'CT-AP-IV'): Protocol
{
    return Protocol::where('institution_id', $case->institution_id)->where('code', $code)->firstOrFail();
}

function raAuthorize(ImagingCase $case): void
{
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => raProtocol($case)->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionMissing('error');
}

it('lets an authorized case through: radiologist authorizes, technologist verifies safety and acquires', function () {
    $case = raCase();
    raAuthorize($case);
    expect(app(ClinicalGuard::class)->authorizationBlocker($case->refresh()))->toBeNull();
    $tech = demoUser('demo-sp', 'technologist');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    act($tech, $case, 'record_acquisition')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::AcquisitionComplete);
});

it('blocks a legacy PROTOCOL_ASSIGNED case without a radiologist authorization, and the technologist can escalate it', function () {
    $case = raCase();
    // Legacy data: a protocol set on the case (e.g. a former technologist selection) with no decision at all.
    ImagingCase::where('id', $case->id)->update(['protocol_id' => raProtocol($case)->id, 'state' => CaseState::ProtocolAssigned->value]);
    $tech = demoUser('demo-sp', 'technologist');
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error', fn ($e) => str_contains($e, 'radiologist authorization'));
    expect($case->refresh()->state)->toBe(CaseState::ProtocolAssigned);
    act($tech, $case, 'escalate', ['reason' => 'Legacy protocol without radiologist authorization (synthetic).'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::Escalated);
});

it('blocks a legacy READY case whose decision has no bindings, or was recorded by someone who is not a radiologist', function () {
    $case = raCase();
    raAuthorize($case);
    $tech = demoUser('demo-sp', 'technologist');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    $d = $case->decisions()->latest('id')->first();

    ClinicianDecision::where('id', $d->id)->update(['facts_fingerprint' => null]); // pre-binding legacy decision
    act($tech, $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, 'radiologist authorization'));

    ClinicianDecision::where('id', $d->id)->update(['facts_fingerprint' => ClinicalGuard::factsFingerprint($case->refresh()), 'reviewer_id' => $tech->id]);
    act($tech, $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, 'radiologist authorization'));
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition)->and($case->decisions()->count())->toBe(1); // history kept
});

it('blocks acquisition when the case protocol no longer matches the authorized one', function () {
    $case = raCase();
    raAuthorize($case);
    $tech = demoUser('demo-sp', 'technologist');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    ImagingCase::where('id', $case->id)->update(['protocol_id' => raProtocol($case, 'CT-AP-NC')->id]); // tampered / legacy change
    act($tech, $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, 'radiologist authorization'));
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);
});

it('outdates the authorization when the linked order changes right before acquisition', function () {
    $case = raCase();
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->post(route('orders.store'), ['mode' => 'text', 'text' => 'CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.'])->assertRedirect();
    $o = ImagingOrder::latest('id')->firstOrFail();
    $this->actingAs($nurse)->post(route('orders.link', $o), ['case_id' => $case->id, 'version' => $o->version])->assertSessionMissing('error');
    raAuthorize($case->refresh());
    $tech = demoUser('demo-sp', 'technologist');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');

    // Indication changes on the order (material) just before acquisition.
    $o->refresh();
    $this->actingAs($nurse)->post(route('orders.amend', $o), ['text' => 'CT abdomen and pelvis with IV contrast. Indication: suspected appendicitis.', 'version' => $o->version]);
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');
    expect($case->refresh()->state)->not->toBe(CaseState::AcquisitionComplete);
    expect(app(ClinicalGuard::class)->progressionBlockers($case))->not->toBeEmpty();
});

it('treats a new order linked after the authorization as a material change, and re-linking the same order as a no-op', function () {
    $case = raCase();
    raAuthorize($case);
    $tech = demoUser('demo-sp', 'technologist');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->post(route('orders.store'), ['mode' => 'text', 'text' => 'CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.'])->assertRedirect();
    $o = ImagingOrder::latest('id')->firstOrFail();
    $this->actingAs($nurse)->post(route('orders.link', $o), ['case_id' => $case->id, 'version' => $o->version])->assertSessionMissing('error');

    expect($case->refresh()->state)->toBe(CaseState::Hold)
        ->and($case->decisions()->latest('id')->first()->is_stale)->toBeTrue()
        ->and(app(ClinicalGuard::class)->authorizationBlocker($case))->not->toBeNull();
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');

    // Idempotent re-link: no new version, no new history entry, no new case change.
    $o->refresh();
    [$ov, $hist, $cv] = [$o->version, count($o->history ?? []), $case->refresh()->version];
    $this->actingAs($nurse)->post(route('orders.link', $o), ['case_id' => $case->id, 'version' => $o->version])->assertSessionMissing('error');
    expect($o->refresh()->version)->toBe($ov)->and(count($o->history ?? []))->toBe($hist)->and($case->refresh()->version)->toBe($cv);
});

it('never treats an unknown contrast as confirmed', function () {
    expect(\App\Domain\Orders\OrderCaseCheck::contrastMatches(null, 'iv_iodinated'))->toBeFalse()
        ->and(\App\Domain\Orders\OrderCaseCheck::contrastMatches(null, 'none'))->toBeFalse()
        ->and(\App\Domain\Orders\OrderCaseCheck::contrastMatches('requested', 'none'))->toBeFalse();
});

it('keeps a modify-protocol decision valid for its own protocol only', function () {
    $case = scenarioCase('demo-sp', 'worked_example'); // already in PROTOCOL_REVIEW with an open finding
    $rad = caseRadiologist($case);
    act($rad, $case, 'record_decision', ['decision' => DecisionType::ModifyProtocol->value, 'protocol_id' => raProtocol($case, 'CT-AP-NC')->id, 'reason' => 'Non-contrast given the prior reaction (simulated).'])->assertSessionMissing('error');
    expect(app(ClinicalGuard::class)->authorizationBlocker($case->refresh()))->toBeNull();
    ImagingCase::where('id', $case->id)->update(['protocol_id' => raProtocol($case)->id]);
    expect(app(ClinicalGuard::class)->authorizationBlocker($case->refresh()))->not->toBeNull();
});
