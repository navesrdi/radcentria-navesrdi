<?php

use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\CaseState;
use App\Models\ImagingCase;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => seedDemo());

it('shows the US-style physician-first example on the left and the Brazil-style standing-protocol example on the right', function () {
    $this->get('/')->assertInertia(fn ($p) => $p
        ->where('institutions.0.name', 'US Medical Center')->where('institutions.0.preset', 'physician_first')->where('institutions.0.exampleLabel', 'US-style example')
        ->where('institutions.1.name', 'Brazilian Medical Center')->where('institutions.1.preset', 'standing_protocol')->where('institutions.1.exampleLabel', 'Brazil-style example'));
});

it('orders the worklist deterministically: urgent, then on hold, then needs a clinician, then routine', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $routine = scenarioCase('demo-sp', 'routine');
    $worked = scenarioCase('demo-sp', 'worked_example'); // ESCALATED -> needs a clinician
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
    expect($case->refresh()->state)->toBe(CaseState::Escalated);
    act($rad, $case, 'record_decision', ['decision' => 'request_information', 'reason' => 'Need outside records'])->assertSessionMissing('error');
    expect($case->decisions()->latest('id')->first()->evidence_ids)->toBe([]);
});

it('renames existing demo institutions through a data migration (no reset needed)', function () {
    DB::table('institutions')->where('slug', 'demo-sp')->update(['name' => 'Demo Hospital São Paulo']);
    (require database_path('migrations/2026_12_01_000300_rename_demo_institutions.php'))->up();
    expect(DB::table('institutions')->where('slug', 'demo-sp')->value('name'))->toBe('Brazilian Medical Center');
});
