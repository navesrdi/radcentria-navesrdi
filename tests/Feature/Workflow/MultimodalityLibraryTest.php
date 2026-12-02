<?php

use App\Domain\Agent\AgentTools;
use App\Domain\Protocols\ModalityLibrary;
use App\Models\Institution;
use App\Models\Protocol;

beforeEach(fn () => seedDemo());

it('lists the library by modality with DRAFT placeholders and planned modules', function () {
    $this->actingAs(demoUser('demo-sp', 'technologist'))->get(route('protocols'))->assertOk()->assertInertia(fn ($p) => $p
        ->component('staff/protocols')
        ->where('modalities', ModalityLibrary::MODALITIES)
        ->where('protocols', fn ($list) => collect($list)->pluck('modality')->unique()->sort()->values()->all() === ['CT', 'MR', 'US', 'XR'])
        ->where('modules', fn ($m) => collect($m)->where('status', 'implemented')->pluck('key')->all() === ['ct-iodinated', 'mri-safety', 'gbca']));
});

it('never lets a DRAFT placeholder be selected, approved by a radiologist or returned to Marie', function () {
    $case = scenarioCase('demo-sp', 'worked_example');
    $mr = Protocol::where('institution_id', $case->institution_id)->where('code', 'MR-BRAIN-DRAFT')->firstOrFail();
    expect($mr->status)->toBe('DRAFT')->and($mr->standing_eligible)->toBeFalse();

    act(demoUser('demo-sp', 'radiologist'), $case, 'record_decision', ['decision' => 'modify_protocol', 'protocol_id' => $mr->id, 'reason' => 'Simulated'])
        ->assertSessionHas('error');
    expect($case->refresh()->protocol_id)->not->toBe($mr->id);

    [$result] = (fn () => $this->protocols($case))->call(app(AgentTools::class));
    expect(collect($result['protocols'])->pluck('code')->all())->not->toContain('MR-BRAIN-DRAFT')->not->toContain('XR-CHEST-DRAFT');
});

it('adds the placeholders once per institution (idempotent data migration)', function () {
    $migration = require database_path('migrations/2026_12_02_000200_add_multimodality_placeholder_protocols.php');
    $migration->up();
    $migration->up();
    foreach (Institution::pluck('id') as $id) {
        expect(Protocol::where('institution_id', $id)->whereIn('code', array_column(ModalityLibrary::PLACEHOLDERS, 'code'))->count())->toBe(3);
    }
});
