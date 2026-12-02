<?php

use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\CaseState;
use App\Models\ImagingCase;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => seedDemo());

it('offers one fictitious institution with the single RadCentria workflow (no country or workflow choice)', function () {
    $this->get('/')->assertInertia(fn ($p) => $p
        ->has('institutions', 1)
        ->where('institutions.0.name', 'RadCentria Medical Center')
        ->where('institutions.0.presetLabel', 'RadCentria workflow')
        ->where('institutions.0.exampleLabel', 'Patient-centered. Radiologist-led. AI-assisted.'));
});

it('orders the worklist deterministically: urgent, then on hold, then needs a clinician, then routine', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $routine = scenarioCase('demo-sp', 'routine');
    // The technologist raises a concern to the radiologist: ESCALATED -> needs a clinician.
    $worked = app(\App\Domain\Demo\ScenarioFactory::class)->technologistEscalate(scenarioCase('demo-sp', 'worked_example'));
    $hero = scenarioCase('demo-sp', 'hero');              // DRAFT
    app(UrgencyService::class)->raise($hero, null, 'staff', 'test');
    $held = scenarioCase('demo-us', 'routine'); // other institution: not visible to this nurse
    ImagingCase::where('id', $routine->id)->update(['state' => CaseState::Hold->value]);

    $props = $this->actingAs($nurse)->get(route('worklist'))->viewData('page')['props'];
    $rows = collect($props['queue'])->merge($props['others']);
    $byId = $rows->keyBy('id');
    expect($byId[$hero->id]['priority'])->toBe(0)->and($byId[$routine->id]['priority'])->toBe(1)->and($byId[$worked->id]['priority'])->toBe(2);
    foreach (['queue', 'others'] as $list) {
        $priorities = collect($props[$list])->pluck('priority')->all();
        $sorted = $priorities;
        sort($sorted);
        expect($priorities)->toBe($sorted);
    }
    expect($rows->pluck('id'))->not->toContain($held->id);
});

it('configures SQLite for concurrent use (WAL, busy timeout) unless overridden', function () {
    expect(config('database.connections.sqlite.journal_mode'))->toBe('wal')
        ->and(config('database.connections.sqlite.busy_timeout'))->toBe(5000)
        ->and(config('database.connections.sqlite.synchronous'))->toBe('normal');
});

it('leaves no clinical decision preselected and records only sources the radiologist ticks', function () {
    $case = scenarioCase('demo-sp', 'worked_example');
    $rad = demoUser('demo-sp', 'radiologist');
    act($rad, $case, 'record_decision', ['reason' => 'x'])->assertSessionHas('error'); // no decision given -> nothing recorded
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview); // radiologist-led: waits in the radiologist's queue
    act($rad, $case, 'record_decision', ['decision' => 'request_information', 'reason' => 'Need outside records'])->assertSessionMissing('error');
    expect($case->decisions()->latest('id')->first()->evidence_ids)->toBe([]);
});

it('renames existing demo institutions through a data migration (no reset needed)', function () {
    DB::table('institutions')->where('slug', 'demo-sp')->update(['name' => 'Demo Hospital São Paulo']);
    (require database_path('migrations/2026_12_01_000300_rename_demo_institutions.php'))->up();
    expect(DB::table('institutions')->where('slug', 'demo-sp')->value('name'))->toBe('Brazilian Medical Center');
});

it('unifies existing institutions through a data migration (no reset needed, history untouched)', function () {
    DB::table('institutions')->where('slug', 'demo-sp')->update(['name' => 'Brazilian Medical Center', 'preset' => 'standing_protocol', 'settings' => json_encode(['protocol_assignment_actor' => 'technologist'])]);
    $cases = DB::table('imaging_cases')->count();
    (require database_path('migrations/2026_12_08_000100_single_radiologist_led_workflow.php'))->up();
    $row = DB::table('institutions')->where('slug', 'demo-sp')->first();
    expect($row->name)->toBe('RadCentria Partner Hospital')->and($row->preset)->toBe('physician_first')
        ->and(json_decode($row->settings, true)['protocol_assignment_actor'])->toBe('radiologist')
        ->and(DB::table('institutions')->where('slug', 'demo-us')->value('name'))->toBe('RadCentria Medical Center')
        ->and(DB::table('imaging_cases')->count())->toBe($cases);
});
