<?php

use App\Domain\Orders\OrderInterpreter;
use App\Domain\Orders\OrderScenarios;
use App\Domain\Orders\OrderService;
use App\Domain\Workflow\WorkflowException;
use App\Models\ImagingOrder;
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
        ->and($p['adaptations'][0]['refs'])->toBe(['acr-mri-accreditation-head'])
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
    expect($o->version)->toBe(2)->and($o->proposal['status'])->toBe('proposed')->and($o->proposal['base']['code'])->toBe('CT-AP-NC')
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
    expect(ImagingOrder::latest('id')->first()->status)->toBe('suspended');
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
