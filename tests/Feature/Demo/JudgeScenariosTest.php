<?php

use App\Domain\Workflow\CaseState;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Institution;
use App\Models\ReportVersion;

beforeEach(fn () => seedDemo());

function startScenario($test, string $slug, string $scenario)
{
    $inst = Institution::where('slug', $slug)->firstOrFail();

    return $test->post(route('demo.sandbox'), ['institution_id' => $inst->id, 'scenario' => $scenario]);
}

it('starts every judge journey at "Exam requested": the sandbox case has a linked, interpreted requisition', function () {
    startScenario($this, 'demo-sp', 'ct')->assertRedirect();
    $case = ImagingCase::where('is_sandbox', true)->latest('id')->first();
    $order = ImagingOrder::where('imaging_case_id', $case->id)->first();
    expect($order)->not->toBeNull()
        ->and($order->sandbox_key)->toBe($case->sandbox_key)
        ->and($order->fields['modality']['value'])->toBe('CT')
        ->and($order->fields['contrast_requested']['value'])->toBe('requested');
});

it('opens the urgent handoff scenario with a submitted case, an open patient alert and a guide that says who acts', function () {
    startScenario($this, 'demo-us', 'urgent')->assertRedirect();
    $case = ImagingCase::where('is_sandbox', true)->latest('id')->first();
    expect($case->state)->toBe(CaseState::IntakeSubmitted)
        ->and($case->urgentAlerts()->where('status', 'OPEN')->count())->toBe(1);
    // The urgent scenario's own steps are the guidance (no duplicate banner): nurse first, physician-only resolution.
    $this->get(route('home'))->assertInertia(fn ($p) => $p
        ->where('demoGuide.alert', null)
        ->where('demoGuide.steps.1.key', 'u-ack')->where('demoGuide.steps.1.role', 'nurse')
        ->where('demoGuide.current', 1)
        ->where('demoGuide.steps.3.key', 'u-refer')
        ->where('demoGuide.steps.3.detail', fn ($d) => str_contains($d, 'requires a physician'))
        ->where('demoGuide.steps.4.role', 'radiologist'));
});

it('opens Protocol Intelligence as the sandbox radiologist on a linked MRI order', function () {
    $r = startScenario($this, 'demo-sp', 'protocol');
    $order = ImagingOrder::latest('id')->first();
    $r->assertRedirect(route('orders.show', $order));
    expect(auth()->user()->role->value)->toBe('radiologist')
        ->and(auth()->user()->sandbox_key)->toBe($order->sandbox_key)
        ->and($order->imaging_case_id)->not->toBeNull()
        ->and(collect($order->proposal['adaptations'])->pluck('id')->all())->toBe(['mr.mesial_temporal']);
    $this->get(route('orders.show', $order))->assertOk();
});

it('opens AfterSign on a closed sandbox case with a signed synthetic report and drafted items awaiting review', function () {
    $r = startScenario($this, 'demo-sp', 'aftersign');
    $case = ImagingCase::where('is_sandbox', true)->latest('id')->first();
    $r->assertRedirect(route('cases.show', $case));
    expect($case->state)->toBe(CaseState::Complete)
        ->and(ReportVersion::where('imaging_case_id', $case->id)->where('status', 'final')->count())->toBe(1)
        ->and(FollowupItem::where('imaging_case_id', $case->id)->where('status', 'AWAITING_REVIEW')->count())->toBeGreaterThan(0);
    $this->get(route('cases.show', $case))->assertOk();
});

it('keeps scenarios private: another visitor cannot open the order or the case', function () {
    startScenario($this, 'demo-sp', 'protocol');
    $order = ImagingOrder::latest('id')->first();
    auth()->logout();
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->get(route('orders.show', $order))->assertForbidden();
    expect(fn () => startScenario($this, 'demo-sp', 'nonsense'))->not->toThrow(Exception::class);
});
