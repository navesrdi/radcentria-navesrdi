<?php

use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Orders\OrderCaseCheck;
use App\Domain\Orders\OrderScenarios;
use App\Domain\Orders\OrderService;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\ClinicalGuard;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Protocol;

/*
 * Release-candidate audit, block 1 (A1/A2): the order ↔ plan ↔ protocol ↔ acquisition chain must hold on the CURRENT
 * persisted state at every dependent transition, and two decisions on the same version must never both apply.
 * Each test tries to get around a protection, not just walk the happy path.
 */

beforeEach(fn () => seedDemo());

function rcProtocol(ImagingCase $case, string $code): Protocol
{
    return Protocol::where('institution_id', $case->institution_id)->where('code', $code)->firstOrFail();
}

/** SP routine case (CT abdomen/pelvis with IV iodinated contrast) at READY_FOR_ACQUISITION via the standing protocol. */
function rcReady(): ImagingCase
{
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
    $tech = demoUser('demo-sp', 'technologist');
    act(caseRadiologist($case), $case, 'select_protocol', ['protocol_id' => rcProtocol($case, 'CT-AP-IV')->id, 'reason' => 'Routine assignment (synthetic).'])->assertSessionMissing('error');
    act($tech, $case, 'confirm_safety_check')->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);

    return $case;
}

function rcOrder(string $text, string $slug = 'demo-sp', string $role = 'nurse'): ImagingOrder
{
    test()->actingAs(demoUser($slug, $role))->post(route('orders.store'), ['mode' => 'text', 'text' => $text])->assertRedirect();

    return ImagingOrder::latest('id')->firstOrFail();
}

function rcLink(ImagingOrder $o, ImagingCase $case, string $role = 'nurse')
{
    $o->refresh();

    return test()->actingAs(demoUser('demo-sp', $role))->post(route('orders.link', $o), ['case_id' => $case->id, 'version' => $o->version]);
}

/** Simulates a stale or tampered client: the state column says READY whatever happened since. */
function rcForceReady(ImagingCase $case): void
{
    ImagingCase::where('id', $case->id)->update(['state' => CaseState::ReadyForAcquisition->value]);
}

// ---------- A1: exact reproduction of the audit ----------

it('A1 (audit): refuses to link a no-contrast order to a READY contrast CT, and a cancelled order can no longer support ACQUISITION_COMPLETE', function () {
    $case = rcReady();
    $tech = demoUser('demo-sp', 'technologist');

    // 1. The incompatible order (no contrast) is refused at link time; nothing is attached.
    $nc = rcOrder('CT abdomen and pelvis without contrast. Indication: follow-up of abdominal pain.');
    rcLink($nc, $case)->assertSessionHas('error', fn ($e) => str_contains($e, 'does not match') && str_contains($e, 'Contrast'));
    expect($nc->refresh()->imaging_case_id)->toBeNull();

    // 2. A compatible order links; then it is cancelled after READY and before acquisition.
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    rcLink($o, $case)->assertSessionMissing('error');
    expect($o->refresh()->imaging_case_id)->toBe($case->id)->and($o->reconciled_signature['contrast_requested'])->toBe('requested');
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('orders.decide', $o), ['action' => 'cancel', 'note' => 'Requester cancelled (synthetic).', 'version' => $o->version])->assertSessionMissing('error');

    // Readiness is recalculated: the case leaves READY (hold) and the history keeps what happened.
    expect($case->refresh()->state)->toBe(CaseState::Hold)
        ->and(collect($o->refresh()->history)->pluck('event'))->toContain('proposal_cancel', 'case_authorizations_invalidated', 'linked_to_case')
        ->and($o->material_changed_at)->not->toBeNull();
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');
    expect($case->refresh()->state)->not->toBe(CaseState::AcquisitionComplete);

    // 3. Even a client that still believes the case is READY cannot record the acquisition.
    rcForceReady($case);
    act($tech, $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, 'cancelled'));
    expect($case->refresh()->state)->toBe(CaseState::ReadyForAcquisition);
});

it('A1: an order amended after READY (contrast removed) holds the case; acknowledging the change cannot release an incompatible plan', function () {
    $case = rcReady();
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    rcLink($o, $case)->assertSessionMissing('error');
    $this->post(route('orders.amend', $o->refresh()), ['text' => 'CT abdomen and pelvis without contrast. Indication: follow-up of abdominal pain.', 'version' => $o->version])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::Hold);

    rcForceReady($case);
    act(demoUser('demo-sp', 'technologist'), $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, 'Contrast') && str_contains($e, 'reconcile'));

    // The radiologist's acknowledgement is refused while the plan (IV contrast) contradicts the order (no contrast).
    $rad = demoUser('demo-sp', 'radiologist');
    $this->actingAs($rad)->post(route('orders.case-reviewed', $o->refresh()), ['note' => 'Seen.', 'version' => $o->version])->assertSessionHas('error', fn ($e) => str_contains($e, 'disagrees'));
    expect($o->refresh()->case_review_required)->toBeTrue();

    // Explicit reconciliation: the radiologist changes the plan with a documented decision, THEN reconciles the order.
    ImagingCase::where('id', $case->id)->update(['state' => CaseState::Hold->value]);
    act($rad, $case->refresh(), 'record_decision', ['decision' => 'modify_protocol', 'protocol_id' => rcProtocol($case, 'CT-AP-NC')->id, 'reason' => 'Order now requests no contrast (simulated).'])->assertSessionMissing('error');
    $this->actingAs($rad)->post(route('orders.case-reviewed', $o->refresh()), ['note' => 'Plan changed to the non-contrast protocol (simulated).', 'version' => $o->version])->assertSessionMissing('error');
    $o->refresh();
    expect($o->case_review_required)->toBeFalse()->and($o->reconciled_signature['contrast_requested'])->toBe('none')
        ->and($o->reconciled_by)->toContain('radiologist')
        ->and(app(ClinicalGuard::class)->orderBlockers($case->refresh()))->toBe([]);
});

it('A1: a suspended order after READY blocks acquisition; a newer active reconciled order supersedes it (history kept on both)', function () {
    $case = rcReady();
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    rcLink($o, $case)->assertSessionMissing('error');
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('orders.decide', $o->refresh()), ['action' => 'suspend', 'note' => 'On hold (synthetic).', 'version' => $o->version])->assertSessionMissing('error');
    expect(implode(' ', app(ClinicalGuard::class)->progressionBlockers($case->refresh())))->toContain('suspended');

    $new = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain (replacement order).');
    rcLink($new, $case)->assertSessionMissing('error');
    expect(app(ClinicalGuard::class)->orderBlockers($case->refresh()))->toBe([])
        ->and($o->refresh()->imaging_case_id)->toBe($case->id)->and($o->status)->toBe('suspended');
});

it('A1: refuses orders for another patient, non-operational FHIR intents, another modality or region, and conflicting contrast', function () {
    $case = rcReady();
    $nurse = demoUser('demo-sp', 'nurse');
    // FHIR fixture names Patient/fixture-patient-1: not this case's patient (and an MR order, not this CT).
    $this->actingAs($nurse)->post(route('orders.store'), ['mode' => 'fixture', 'fixture' => 'sr-fixture-encephalitis']);
    rcLink(ImagingOrder::latest('id')->first(), $case)->assertSessionHas('error', fn ($e) => str_contains($e, 'Patient identity'));

    // FHIR R5 active + intent "proposal" is not an operational order: never received, never linkable, never confirmable.
    $sr = OrderScenarios::fhirFixtures()['sr-fixture-encephalitis'];
    $sr['intent'] = 'proposal';
    $svc = app(OrderService::class);
    $m = $svc->fromServiceRequest($sr, 'R5');
    $p = $svc->create($nurse->institution, null, $nurse, 'fhir_fixture', $m['text'], $sr, 'R5', status: $m['status'], intent: $m['intent']);
    expect($p->status)->toBe('not_actionable')->and($p->fhir_intent)->toBe('proposal');
    rcLink($p, $case)->assertSessionHas('error', fn ($e) => str_contains($e, 'non-operational'));
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('orders.decide', $p->refresh()), ['action' => 'approve', 'note' => 'x', 'version' => $p->version])->assertSessionHas('error');
    expect($p->refresh()->status)->toBe('not_actionable');

    rcLink(rcOrder('CT head without contrast. Indication: headache.'), $case)->assertSessionHas('error', fn ($e) => str_contains($e, 'Region'));
    rcLink(rcOrder('MRI abdomen and pelvis with contrast. Indication: pain.'), $case)->assertSessionHas('error', fn ($e) => str_contains($e, 'Modality'));
    rcLink(rcOrder('CT abdomen and pelvis with IV contrast. Contrast: no. Indication: pain.'), $case)->assertSessionHas('error', fn ($e) => str_contains($e, 'conflicting'));
});

it('A1: a material order change makes an earlier consent outdated when the institution requires consent', function () {
    $case = rcReady();
    $snap = $case->policy_snapshot;
    $snap['settings']['consent_required'] = true;
    ImagingCase::where('id', $case->id)->update(['policy_snapshot' => json_encode($snap)]);
    $nurse = demoUser('demo-sp', 'nurse');
    app(FactService::class)->record($case->refresh(), $nurse, FactSource::StaffConfirmed, [['key' => 'consent_status', 'value' => 'given']], null);
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    rcLink($o, $case)->assertSessionMissing('error');
    // Linking an order AFTER the radiologist authorization is a material change: authorization and consent are outdated.
    expect(app(ClinicalGuard::class)->consentBlocker($case->refresh()))->toContain('confirm consent again')
        ->and(app(ClinicalGuard::class)->authorizationBlocker($case))->not->toBeNull()
        ->and($case->state)->toBe(CaseState::Hold);
    // Consent documented again for the current plan is current.
    $this->travel(2)->seconds();
    app(FactService::class)->record($case->refresh(), $nurse, FactSource::StaffConfirmed, [['key' => 'consent_status', 'value' => 'given', 'supersedes_id' => app(FactService::class)->current($case)['consent_status']->id]], null);
    expect(app(ClinicalGuard::class)->consentBlocker($case->refresh()))->toBeNull();

    $this->travel(5)->seconds();
    $this->actingAs($nurse)->post(route('orders.decide', $o->refresh()), ['action' => 'suspend', 'note' => 'Paused (synthetic).', 'version' => $o->version])->assertSessionMissing('error');
    expect(app(ClinicalGuard::class)->consentBlocker($case->refresh()))->toContain('confirm consent again');
});

// ---------- A2: current catalog and compare-and-swap ----------

it('A2: approval revalidates the CURRENT catalog: inactive, retired, draft, other-institution and incompatible protocols are refused', function () {
    $rad = demoUser('demo-sp', 'radiologist');
    foreach (['INACTIVE', 'RETIRED', 'DRAFT'] as $status) {
        $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: abdominal pain.');
        expect($o->proposal['base']['selectable'])->toBeTrue();
        $p = rcProtocol(scenarioCase('demo-sp', 'routine'), 'CT-AP-IV');
        $p->update(['status' => $status]); // retired between the proposal and the approval
        $this->actingAs($rad)->post(route('orders.decide', $o), ['action' => 'approve', 'note' => 'ok', 'version' => $o->version])
            ->assertSessionHas('error', fn ($e) => str_contains($e, $status));
        expect($o->refresh()->status)->not->toBe('protocol_confirmed');
        $p->update(['status' => 'APPROVED']);
    }

    // A tampered proposal pointing at another institution's protocol.
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: abdominal pain.');
    $prop = $o->proposal;
    $prop['base']['protocolId'] = rcProtocol(scenarioCase('demo-us', 'routine'), 'CT-AP-IV')->id;
    ImagingOrder::where('id', $o->id)->update(['proposal' => json_encode($prop)]);
    $this->actingAs($rad)->post(route('orders.decide', $o), ['action' => 'approve', 'note' => 'ok', 'version' => $o->version])->assertSessionHas('error', fn ($e) => str_contains($e, 'catalog'));

    // A tampered proposal pointing at a protocol whose contrast contradicts the order.
    $o = rcOrder('CT abdomen and pelvis without contrast. Indication: abdominal pain.');
    $prop = $o->proposal;
    $prop['base']['protocolId'] = rcProtocol(scenarioCase('demo-sp', 'routine'), 'CT-AP-IV')->id;
    ImagingOrder::where('id', $o->id)->update(['proposal' => json_encode($prop)]);
    $this->actingAs($rad)->post(route('orders.decide', $o), ['action' => 'approve', 'note' => 'ok', 'version' => $o->version])->assertSessionHas('error', fn ($e) => str_contains($e, 'no contrast'));
});

it('A2: only the radiologist confirms a protocol proposal, even one without adaptations (radiologist-led)', function () {
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: abdominal pain.');
    expect($o->proposal['adaptations'])->toBe([]);
    $this->actingAs(demoUser('demo-sp', 'technologist'))->post(route('orders.decide', $o), ['action' => 'approve', 'note' => 'Technologist approval (simulated).', 'version' => $o->version])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'Only the radiologist'));
    expect($o->refresh()->status)->not->toBe('protocol_confirmed');
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('orders.decide', $o), ['action' => 'approve', 'note' => 'Radiologist approval (simulated).', 'version' => $o->version])
        ->assertSessionMissing('error');
    expect($o->refresh()->status)->toBe('protocol_confirmed');
});

it('A2: a second decision based on the same version is rejected with a recoverable message; the first one is preserved', function () {
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: abdominal pain.');
    $v = $o->version;
    $rad = demoUser('demo-sp', 'radiologist');
    $this->actingAs($rad)->post(route('orders.decide', $o), ['action' => 'approve', 'note' => 'First decision (simulated).', 'version' => $v])->assertSessionMissing('error');
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('orders.decide', $o), ['action' => 'cancel', 'note' => 'Second, stale.', 'version' => $v])
        ->assertSessionHas('error', 'This case was updated by another professional. Review the latest information before continuing.');
    $o->refresh();
    expect($o->status)->toBe('protocol_confirmed')->and($o->proposal['decision']['note'])->toBe('First decision (simulated).')
        ->and(collect($o->history)->where('event', 'proposal_approve')->count())->toBe(1)
        ->and(collect($o->history)->where('event', 'proposal_cancel')->count())->toBe(0);
    // JSON clients get a 409 they can recover from.
    $this->postJson(route('orders.decide', $o), ['action' => 'reject', 'note' => 'stale', 'version' => $v])->assertStatus(409);

    // Same for the case workflow: two radiologist decisions on the same case version.
    $case = app(ScenarioFactory::class)->technologistEscalate(app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9));
    $case->refresh();
    $usRad = demoUser('demo-sp', 'radiologist');
    $first = act($usRad, $case, 'record_decision', ['decision' => 'approve', 'protocol_id' => rcProtocol($case, 'CT-AP-IV')->id, 'reason' => 'First (simulated).']);
    $first->assertSessionMissing('error');
    $staleVersion = $case->version;
    $this->actingAs($usRad)->post(route('cases.action', [$case, 'record_decision']), ['decision' => 'decline', 'reason' => 'Second (simulated).', 'version' => $staleVersion])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'updated by another professional'));
    expect($case->refresh()->decisions()->count())->toBe(1);
});

// ---------- Re-audit of 39e3693 (17/20): every readiness requirement is re-checked at the acquisition gate ----------

it('re-audit: an order back in needs_info (information requested) blocks acquisition and holds the case', function () {
    $case = rcReady();
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    rcLink($o, $case)->assertSessionMissing('error');
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('orders.decide', $o->refresh()), ['action' => 'request_info', 'note' => 'Which phase? (synthetic)', 'version' => $o->version])->assertSessionMissing('error');
    expect($o->refresh()->status)->toBe('needs_info')->and($case->refresh()->state)->toBe(CaseState::Hold);
    rcForceReady($case);
    act(demoUser('demo-sp', 'technologist'), $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, 'clarified or reviewed'));
});

it('re-audit: a material change of the clinical indication needs reconciliation before acquisition', function () {
    $case = rcReady();
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    rcLink($o, $case)->assertSessionMissing('error');
    $this->post(route('orders.amend', $o->refresh()), ['text' => 'CT abdomen and pelvis with IV contrast. Indication: suspected bowel perforation.', 'version' => $o->version])->assertSessionMissing('error');
    expect($o->refresh()->case_review_required)->toBeTrue()->and($o->case_review_reason)->toContain('indication');
    rcForceReady($case);
    act(demoUser('demo-sp', 'technologist'), $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, 'reconcile'));
});

it('re-audit: changing contrast and then back does NOT restore the invalidated reconciliation (monotonic revisions)', function () {
    $case = rcReady();
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    rcLink($o, $case)->assertSessionMissing('error');
    $this->post(route('orders.amend', $o->refresh()), ['text' => 'CT abdomen and pelvis without contrast. Indication: follow-up of abdominal pain.', 'version' => $o->version]);
    $this->post(route('orders.amend', $o->refresh()), ['text' => 'CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.', 'version' => $o->version]);
    $o->refresh();
    expect(ImagingOrder::relevantSignature($o->fields)['contrast_requested'])->toBe($o->reconciled_signature['contrast_requested'])
        ->and($o->material_revision)->toBe(2)->and($o->driftedSinceReconciliation())->toBeTrue();
    rcForceReady($case);
    act(demoUser('demo-sp', 'technologist'), $case, 'record_acquisition')->assertSessionHas('error', fn ($e) => str_contains($e, 'reconcile'));
});

it('re-audit: consent recorded in the same second as an order change is still older (versions, not clock)', function () {
    $case = rcReady();
    $snap = $case->policy_snapshot;
    $snap['settings']['consent_required'] = true;
    ImagingCase::where('id', $case->id)->update(['policy_snapshot' => json_encode($snap)]);
    $this->freezeTime();
    $nurse = demoUser('demo-sp', 'nurse');
    $o = rcOrder('CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    rcLink($o, $case)->assertSessionMissing('error');
    app(FactService::class)->record($case->refresh(), $nurse, FactSource::StaffConfirmed, [['key' => 'consent_status', 'value' => 'given']], null);
    $this->actingAs($nurse)->post(route('orders.decide', $o->refresh()), ['action' => 'suspend', 'note' => 'Paused (synthetic).', 'version' => $o->version])->assertSessionMissing('error');
    expect(app(ClinicalGuard::class)->consentBlocker($case->refresh()))->toContain('confirm consent again');
});

it('re-audit: a CT requested with gadolinium never receives or matches the iodinated protocol', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $o = app(OrderService::class)->create($nurse->institution, null, $nurse, 'free_text', 'CT abdomen and pelvis with gadolinium. Indication: pain.');
    expect($o->fields['contrast_requested']['value'])->toBe('gadolinium')->and($o->proposal['base'])->toBeNull();
    $case = rcReady();
    rcLink(rcOrder('CT abdomen and pelvis with gadolinium. Indication: follow-up of abdominal pain.'), $case)->assertSessionHas('error', fn ($e) => str_contains($e, 'gadolinium'));
});

it('re-audit: legacy FHIR orders without a verifiable intent, unknown contrast and missing side are blockers, not passes', function () {
    $case = rcReady();
    $nurse = demoUser('demo-sp', 'nurse');
    $legacy = app(OrderService::class)->create($nurse->institution, null, $nurse, 'free_text', 'CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    ImagingOrder::where('id', $legacy->id)->update(['raw_resource' => json_encode(['resourceType' => 'ServiceRequest', 'id' => 'legacy-1', 'subject' => ['reference' => 'Patient/x']]), 'fhir_intent' => null]);
    expect(implode(' ', OrderCaseCheck::problems($legacy->refresh(), $case)))->toContain('no verifiable intent');

    $unknown = app(OrderService::class)->create($nurse->institution, null, $nurse, 'free_text', 'CT abdomen and pelvis. Indication: follow-up of abdominal pain.');
    expect(implode(' ', OrderCaseCheck::problems($unknown, $case)))->toContain('does not state whether contrast');
    rcLink($unknown, $case)->assertSessionMissing('error'); // missing information may be linked…
    expect(implode(' ', app(ClinicalGuard::class)->progressionBlockers($case->refresh())))->toContain('does not state whether contrast'); // …but blocks readiness

    $ankle = new ImagingCase(['institution_id' => $case->institution_id, 'sandbox_key' => null, 'modality' => 'XR', 'body_region' => 'Ankle', 'contrast' => 'none']);
    $xr = app(OrderService::class)->create($nurse->institution, null, $nurse, 'free_text', 'X-ray ankle without contrast. Indication: pain after a fall today.');
    expect(implode(' ', OrderCaseCheck::problems($xr, $ankle)))->toContain('Laterality is not stated');
});
