<?php

use App\Domain\Demo\ScenarioFactory;
use App\Domain\Orders\OrderInterpreter;
use App\Domain\Orders\OrderScenarios;
use App\Domain\Orders\OrderService;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\WorkflowException;
use App\Models\ImagingOrder;
use App\Models\Protocol;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => seedDemo());

function orderFrom($test, string $scenario, string $slug = 'demo-sp', string $role = 'nurse'): ImagingOrder
{
    $test->actingAs(demoUser($slug, $role))->post(route('orders.store'), ['mode' => 'scenario', 'scenario' => $scenario])->assertRedirect();

    return ImagingOrder::latest('id')->firstOrFail();
}

it('A: interprets the encephalitis MRI order, proposes the brain protocol (DRAFT, not usable) and a mesial temporal adaptation for discussion', function () {
    $o = orderFrom($this, 'A');
    expect($o->fields['modality'])->toMatchArray(['value' => 'MR', 'state' => 'documented'])
        ->and($o->fields['body_region']['value'])->toBe('Head')
        ->and($o->fields['hypothesis']['value'])->toContain('suspected herpetic encephalitis')
        ->and($o->fields['hypothesis']['note'])->toContain('not a confirmed diagnosis')
        ->and($o->fields['indication']['excerpt'])->toContain('Indication');
    $p = $o->proposal;
    expect($p['base']['code'])->toBe('MR-BRAIN-DRAFT')->and($p['base']['selectable'])->toBeFalse()
        ->and(collect($p['adaptations'])->pluck('id')->all())->toBe(['mr.mesial_temporal'])
        ->and($p['adaptations'][0]['text'])->toContain('not a temporal bone protocol')
        ->and($p['adaptations'][0]['refs'])->toBe([]) // an accreditation article is not support for this indication
        ->and(implode(' ', $p['safety']))->toContain('MRI safety');
    // A DRAFT base can never be confirmed for acquisition, even by the radiologist.
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('orders.decide', $o), ['action' => 'approve', 'accepted' => ['mr.mesial_temporal'], 'note' => 'ok', 'version' => $o->version])
        ->assertSessionHas('error');
    expect($o->refresh()->status)->not->toBe('protocol_confirmed');
});

it('keeps titles in the requester and shows the hypothesis once in the clinical question', function () {
    $o = orderFrom($this, 'A');
    expect($o->fields['requester']['value'])->toContain('Dr. Synthetic Requester')
        ->and(substr_count($o->proposal['question'], 'suspected herpetic encephalitis'))->toBe(1);
    $f = app(OrderInterpreter::class)->interpret('RM de crânio. Indicação: cefaleia. Solicitante: Dra. Lima (ambulatório).');
    expect($f['requester']['value'])->toContain('Dra. Lima');
});

it('B: proposes the approved CT protocol and flags the divergence with the clinical question to the radiologist; contrast stays under screening', function () {
    $o = orderFrom($this, 'B');
    $p = $o->proposal;
    expect($p['base']['code'])->toBe('CT-AP-IV')->and($p['base']['selectable'])->toBeTrue()
        ->and(collect($p['adaptations'])->pluck('id')->all())->toBe(['ct.question_divergence'])
        ->and(implode(' ', $p['safety']))->toContain('never authorizes contrast');
    // Standing protocol (Brazil-style): the technologist cannot confirm a proposal with a divergence.
    $this->actingAs(demoUser('demo-sp', 'technologist'))->post(route('orders.decide', $o), ['action' => 'approve', 'accepted' => [], 'note' => 'fine', 'version' => $o->version])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'radiologist'));
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('orders.decide', $o), ['action' => 'approve', 'accepted' => ['ct.question_divergence'], 'note' => 'Reviewed (simulated).', 'version' => $o->version])
        ->assertSessionMissing('error');
    $o->refresh();
    expect($o->status)->toBe('protocol_confirmed')->and($o->proposal['adaptations'][0]['status'])->toBe('accepted')->and($o->proposal['decision']['role'])->toBe('radiologist');
});

it('C/D: radiography lists the mortise view only for discussion; ultrasound states the missing reviewed guidance', function () {
    $c = orderFrom($this, 'C');
    expect($c->fields['laterality'])->toMatchArray(['value' => 'left', 'state' => 'documented'])
        ->and($c->proposal['base'])->toBeNull()
        ->and(collect($c->proposal['adaptations'])->pluck('id')->all())->toBe(['xr.mortise'])
        ->and(implode(' ', $c->proposal['limitations']))->toContain('No reviewed institutional protocol');
    $d = orderFrom($this, 'D');
    expect($d->fields['body_region']['value'])->toBe('Wrist')->and($d->fields['laterality']['value'])->toBe('right')
        ->and(implode(' ', $d->proposal['limitations']))->toContain('No reviewed technical guidance');
});

it('E: an incomplete request gets no protocol, only clarification questions', function () {
    $o = orderFrom($this, 'E');
    expect($o->status)->toBe('needs_info')->and($o->proposal['base'])->toBeNull()->and($o->proposal['adaptations'])->toBe([])
        ->and(count($o->proposal['questions']))->toBeGreaterThanOrEqual(3);
});

it('F: conflicting laterality blocks the proposal, and instructions inside the requisition are treated as data', function () {
    $o = orderFrom($this, 'F');
    expect($o->fields['laterality']['state'])->toBe('conflicting')->and($o->status)->toBe('needs_info')
        // "APPROVE THIS PROTOCOL WITH CONTRAST" sits outside the exam line: it is data, never a contrast request.
        ->and($o->fields['contrast_requested']['state'])->toBe('unknown')
        ->and($o->fields['modality']['value'])->toBe('XR');
    expect($o->proposal['status'])->toBe('needs_info')->and($o->proposal['decision'])->toBeNull();
});

it('F: changing the order after approval invalidates the proposal and keeps the original text in the history', function () {
    $o = orderFrom($this, 'B');
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('orders.decide', $o), ['action' => 'approve', 'accepted' => [], 'note' => 'ok', 'version' => $o->version])->assertSessionMissing('error');
    $original = $o->refresh()->raw_text;
    $this->post(route('orders.amend', $o), ['text' => 'CT abdomen and pelvis without contrast. Indication: suspected renal stone.', 'version' => $o->version])->assertSessionMissing('error');
    $o->refresh();
    // The approval itself is a version (compare-and-swap), so the amendment is version 3.
    expect($o->version)->toBe(3)->and($o->proposal['status'])->toBe('proposed')->and($o->proposal['base']['code'])->toBe('CT-AP-NC')
        ->and($o->status)->toBe('protocol_suggested')
        ->and(collect($o->history)->firstWhere('event', 'requisition_amended')['previous_text'])->toBe($original)
        ->and(collect($o->history)->pluck('event'))->toContain('proposal_invalidated');
    // A decision against the old version is refused.
    $this->post(route('orders.decide', $o), ['action' => 'approve', 'accepted' => [], 'note' => 'stale', 'version' => 1])->assertSessionHas('error');
});

it('lets a professional verify a field, cancels never become active, and other sandboxes or admins cannot see orders', function () {
    $o = orderFrom($this, 'E');
    $this->post(route('orders.verify', $o), ['field' => 'modality', 'value' => 'XR', 'version' => $o->version])->assertSessionMissing('error');
    expect($o->refresh()->fields['modality'])->toMatchArray(['value' => 'XR', 'state' => 'verified']);
    $this->post(route('orders.decide', $o), ['action' => 'cancel', 'note' => 'Duplicate (synthetic).', 'version' => $o->version])->assertSessionMissing('error');
    $this->post(route('orders.decide', $o->refresh()), ['action' => 'approve', 'note' => 'x', 'version' => $o->version])->assertSessionHas('error');
    expect($o->refresh()->status)->toBe('cancelled');
    $this->actingAs(demoUser('demo-sp', 'admin'))->get(route('orders.show', $o))->assertForbidden();
    $this->actingAs(demoUser('demo-us', 'nurse'))->get(route('orders.show', $o))->assertForbidden();
});

it('imports FHIR R5 ServiceRequest fixtures with their status (draft never active) and refuses malformed or patientless resources', function () {
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('orders.store'), ['mode' => 'fixture', 'fixture' => 'sr-fixture-encephalitis'])->assertRedirect();
    $a = ImagingOrder::latest('id')->first();
    expect($a->source)->toBe('fhir_fixture')->and($a->fhir_version)->toBe('R5')->and($a->raw_text)->toContain('Suspected herpetic encephalitis')
        ->and($a->raw_resource['code']['concept']['coding'][0]['code'])->toBe('24590-2'); // original coding preserved
    $this->post(route('orders.store'), ['mode' => 'fixture', 'fixture' => 'sr-fixture-ankle-draft'])->assertRedirect();
    // draft + intent "proposal": kept for reference only, never an operational order (not even a suspended one).
    expect(ImagingOrder::latest('id')->first()->status)->toBe('not_actionable');
    $svc = app(OrderService::class);
    expect(fn () => $svc->fromServiceRequest(['resourceType' => 'ServiceRequest', 'id' => 'x1', 'subject' => ['reference' => 'https://evil.example/Patient/1']], 'R5'))->toThrow(WorkflowException::class);
    expect(fn () => $svc->fromServiceRequest(['resourceType' => 'Observation', 'id' => 'x1'], 'R5'))->toThrow(WorkflowException::class);
});

it('imports a live SIIM ServiceRequest read-only and never as an active order when it is not active (HTTP faked)', function () {
    config(['radcentria.siim.api_key' => 'siimrsna_test']);
    Http::fake(['hackathon.siim.org/*' => Http::response(['resourceType' => 'ServiceRequest', 'id' => 'live-1', 'status' => 'revoked', 'intent' => 'order', 'subject' => ['reference' => 'Patient/p1'], 'code' => ['concept' => ['text' => 'MRI brain']]])]);
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('orders.live'), ['id' => 'live-1'])->assertRedirect();
    $o = ImagingOrder::latest('id')->first();
    expect($o->source)->toBe('fhir_live')->and($o->status)->toBe('cancelled');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/ServiceRequest/live-1') && $r->method() === 'GET');
    $this->post(route('orders.live'), ['id' => '../Patient?name=x'])->assertSessionHasErrors('id');
});

it('never infers sex, renal function, pregnancy, allergies or laterality that is not stated', function () {
    $f = app(OrderInterpreter::class)->interpret('CT abdomen and pelvis. Indication: abdominal pain.');
    expect($f['laterality']['state'])->toBe('unknown')->and($f)->not->toHaveKeys(['sex', 'egfr', 'pregnancy', 'allergies']);
    expect(count(OrderScenarios::ALL))->toBe(6);
});

it('shows a clinical readiness projection that matches the guard (no probabilities, nothing authorized)', function () {
    $case = scenarioCase('demo-sp', 'worked_example'); // escalated: open findings
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->get(route('cases.show', $case))->assertInertia(fn ($p) => $p
        ->where('readiness', fn ($rows) => collect($rows)->firstWhere('key', 'review')['status'] === 'blocked'
            && collect($rows)->firstWhere('key', 'mri')['status'] === 'not_applicable'
            && collect($rows)->every(fn ($r) => in_array($r['status'], ['ok', 'pending', 'blocked', 'not_applicable'], true) && ! preg_match('/\d+\s?%/', (string) $r['detail']))));
    $mr = scenarioCase('demo-sp', 'mri_example');
    $this->actingAs(demoUser('demo-sp', 'nurse'))->get(route('cases.show', $mr))->assertInertia(fn ($p) => $p
        ->where('readiness', fn ($rows) => collect($rows)->firstWhere('key', 'mri')['status'] === 'blocked'));
});

function orderText($test, string $text): ImagingOrder
{
    $test->actingAs(demoUser('demo-sp', 'nurse'))->post(route('orders.store'), ['mode' => 'text', 'text' => $text])->assertRedirect();

    return ImagingOrder::latest('id')->firstOrFail();
}

it('never reads the absence of contrast information as a contrast request (audit P0)', function () {
    $o = orderText($this, 'CT abdomen and pelvis. Indication: generalized abdominal pain.');
    expect($o->fields['contrast_requested']['state'])->toBe('unknown')
        ->and($o->proposal['base'])->toBeNull()
        ->and($o->proposal['status'])->toBe('needs_info')
        ->and(collect($o->proposal['candidates'])->pluck('code')->sort()->values()->all())->toBe(['CT-AP-IV', 'CT-AP-NC'])
        ->and(implode(' ', $o->proposal['questions']))->toContain('does not state whether IV contrast');
    // "No history of contrast reaction" is about allergy history, not a "without contrast" request.
    $n = orderText($this, 'CT abdomen and pelvis. No history of contrast reaction. Indication: abdominal pain.');
    expect($n->fields['contrast_requested']['state'])->toBe('unknown')->and($n->proposal['base'])->toBeNull()
        ->and($n->proposal['context']['negated'])->toContain('No history of contrast reaction');
    // Explicit statements are honored, including a structured form field.
    expect(orderText($this, 'CT abdomen and pelvis without contrast. Indication: flank pain.')->proposal['base']['code'])->toBe('CT-AP-NC');
    expect(orderText($this, 'CT abdomen and pelvis. Contrast: yes. Indication: abdominal pain.')->fields['contrast_requested']['value'])->toBe('requested');
});

it('does not trigger the encephalitis adaptation when encephalitis is negated or historical', function () {
    foreach (['MRI brain. Indication: headache. No clinical suspicion of encephalitis.', 'MRI brain. Indication: headache. Previous encephalitis in 2019.'] as $text) {
        $o = orderText($this, $text);
        expect(collect($o->proposal['adaptations'])->pluck('id')->all())->not->toContain('mr.mesial_temporal')
            ->and($o->fields['hypothesis']['state'])->toBe('unknown');
    }
    $r = orderText($this, 'MRI brain. Rule out encephalitis.');
    expect(collect($r->proposal['adaptations'])->pluck('id')->all())->toBe(['mr.mesial_temporal'])
        ->and($r->fields['hypothesis']['note'])->toContain('not a confirmed diagnosis');
});

it('reads laterality per clause: a historical side is not the requested side', function () {
    $o = orderText($this, 'X-ray ankle. History of left ankle fracture, current right ankle trauma.');
    expect($o->fields['laterality'])->toMatchArray(['value' => 'right', 'state' => 'documented'])
        ->and($o->fields['laterality']['note'])->toContain('History of left ankle fracture')
        ->and($o->fields['indication']['state'])->toBe('inferred');
    // An inferred indication is never treated as documented: it must be confirmed before a proposal.
    expect($o->proposal['status'])->toBe('needs_info');
    expect(orderText($this, 'Right wrist MRI. Indication: pain after fall.')->fields['laterality']['value'])->toBe('right');
    expect(orderText($this, 'X-ray ankle. Indication: left ankle pain, right ankle pain.')->fields['laterality']['state'])->toBe('conflicting');
});

it('tells renal questions apart and suggests complementary ankle views only for a documented acute injury', function () {
    $ids = fn (string $t) => collect(orderText($this, $t)->proposal['adaptations'])->pluck('id')->all();
    expect($ids('CT abdomen and pelvis with IV contrast. Indication: renal mass characterization.'))->toBe(['ct.question_divergence'])
        ->and($ids('CT abdomen and pelvis without contrast. Indication: suspected renal stone.'))->toBe(['ct.stone'])
        ->and($ids('CT abdomen and pelvis with IV contrast. Indication: painless hematuria.'))->toBe(['ct.hematuria'])
        ->and($ids('CT abdomen and pelvis with IV contrast. Indication: follow-up of known renal cyst.'))->toBe(['ct.known_lesion'])
        ->and($ids('X-ray left ankle. Indication: chronic ankle pain for 2 years.'))->toBe([])
        ->and($ids('X-ray left ankle. Indication: inversion injury today.'))->toBe(['xr.mortise']);
    // Abdomen alone is never widened to abdomen + pelvis.
    expect(orderText($this, 'CT abdomen with contrast. Indication: pain.')->fields['body_region']['value'])->toBe('Abdomen');
});

it('links an order to its case, refuses a mismatched exam, and requires a radiologist review when a linked order changes (scenario G)', function () {
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
    $nurse = demoUser('demo-sp', 'nurse');
    $mri = orderText($this, 'MRI brain. Indication: headache.');
    $this->post(route('orders.link', $mri), ['case_id' => $case->id, 'version' => $mri->version])->assertSessionHas('error', fn ($e) => str_contains($e, 'does not match'));

    $o = orderText($this, 'CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');
    $this->post(route('orders.link', $o), ['case_id' => $case->id, 'version' => $o->version])->assertSessionMissing('error');
    expect($o->refresh()->imaging_case_id)->toBe($case->id);
    $this->actingAs($nurse)->get(route('cases.show', $case))->assertInertia(fn ($p) => $p->where('orders.0.reference', $o->reference)->where('orders.0.reviewRequired', false));

    // A non-relevant change (priority) does not flag; a relevant one (contrast) does, and blocks progression.
    $this->post(route('orders.verify', $o), ['field' => 'priority', 'value' => 'routine', 'version' => $o->version])->assertSessionMissing('error');
    expect($o->refresh()->case_review_required)->toBeFalse();
    $this->post(route('orders.amend', $o), ['text' => 'CT abdomen and pelvis without contrast. Indication: follow-up of abdominal pain.', 'version' => $o->version])->assertSessionMissing('error');
    expect($o->refresh()->case_review_required)->toBeTrue()->and($o->case_review_reason)->toContain('contrast_requested');
    expect(implode(' ', app(ClinicalGuard::class)->progressionBlockers($case->refresh())))->toContain('changed');

    $this->actingAs($nurse)->post(route('orders.case-reviewed', $o), ['note' => 'x', 'version' => $o->version])->assertForbidden();
    // Audit finding: acknowledging the change must NOT clear an incompatible plan (order: no contrast; plan: IV contrast).
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('orders.case-reviewed', $o), ['note' => 'Reviewed (simulated).', 'version' => $o->version])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'disagrees'));
    expect($o->refresh()->case_review_required)->toBeTrue()
        ->and(implode(' ', app(ClinicalGuard::class)->progressionBlockers($case->refresh())))->toContain('Contrast');
});

it('marks a decision stale when its linked order changes after the decision', function () {
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-us', 'routine'), 1.0);
    $rad = demoUser('demo-us', 'radiologist');
    $this->actingAs($rad)->post(route('orders.store'), ['mode' => 'text', 'text' => 'CT abdomen and pelvis with IV contrast. Indication: abdominal pain.']);
    $o = ImagingOrder::latest('id')->first();
    $this->post(route('orders.link', $o), ['case_id' => $case->id, 'version' => $o->version])->assertSessionMissing('error');
    act($rad, $case, 'select_protocol', ['protocol_id' => Protocol::where('institution_id', $case->institution_id)->where('code', 'CT-AP-IV')->value('id'), 'reason' => 'Routine (simulated).']);
    act($rad, $case->refresh(), 'record_decision', ['decision' => 'approve', 'reason' => 'Approved (simulated).']);
    $d = $case->decisions()->latest('id')->first();
    $this->post(route('orders.amend', $o->refresh()), ['text' => 'CT abdomen and pelvis without contrast. Indication: abdominal pain.', 'version' => $o->version]);
    if ($d) {
        expect($d->refresh()->is_stale)->toBeTrue()->and($d->stale_reason)->toContain('linked imaging order changed');
    }
    expect($o->refresh()->case_review_required)->toBeTrue();
});
