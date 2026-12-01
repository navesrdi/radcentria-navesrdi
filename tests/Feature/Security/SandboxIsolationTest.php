<?php

use App\Domain\Passport\PassportService;
use App\Models\AgentRun;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

beforeEach(fn () => seedDemo());

/** Start a fresh visitor (new session), create a sandbox, and return its key, case and identities. */
function newVisitorSandbox(string $slug = 'demo-sp'): array
{
    test()->flushSession();
    app('auth')->forgetGuards();
    $institution = Institution::where('slug', $slug)->firstOrFail();
    test()->post(route('demo.sandbox'), ['institution_id' => $institution->id])->assertRedirect();
    $key = session('sandbox_key');
    expect($key)->toBeString()->not->toBe('');
    $case = ImagingCase::findOrFail(session('sandbox_case_id'));
    $users = User::where('sandbox_key', $key)->get()->keyBy(fn ($u) => $u->role->value);

    return ['key' => $key, 'case' => $case, 'users' => $users, 'session' => session()->all()];
}

/** Resume a visitor's session (their cookie). */
function asVisitor(array $v): void
{
    test()->flushSession();
    app('auth')->forgetGuards();
    test()->withSession($v['session']);
}

it('creates a private care team per sandbox and assigns the case to it', function () {
    $a = newVisitorSandbox();

    expect($a['users']->keys()->sort()->values()->all())->toBe(['nurse', 'patient', 'radiologist', 'technologist']);
    expect($a['case']->sandbox_key)->toBe($a['key'])
        ->and($a['case']->assigned_nurse_id)->toBe($a['users']['nurse']->id)
        ->and($a['case']->assigned_technologist_id)->toBe($a['users']['technologist']->id)
        ->and($a['case']->assigned_radiologist_id)->toBe($a['users']['radiologist']->id);
});

it('shows only fixed demo identities on the landing page, plus the visitor\'s own sandbox team', function () {
    $a = newVisitorSandbox();
    $b = newVisitorSandbox();

    asVisitor($a);
    $this->get('/')->assertInertia(fn ($p) => $p
        ->has('institutions.0.users', 5)->has('institutions.1.users', 5)
        ->where('sandbox.caseId', $a['case']->id)
        ->has('sandbox.users', 4)
        ->where('sandbox.users', fn ($users) => collect($users)->pluck('id')->diff($a['users']->pluck('id'))->isEmpty())
    );
    // No sandbox identity of anyone leaks into the shared institution lists.
    $this->get('/')->assertInertia(fn ($p) => $p->where('institutions', fn ($insts) => collect($insts)->flatMap(fn ($i) => collect($i['users'])->pluck('id'))
        ->intersect(User::whereNotNull('sandbox_key')->pluck('id'))->isEmpty()));
});

it('refuses entering another visitor\'s sandbox identity (404, no probing)', function () {
    $a = newVisitorSandbox();
    $b = newVisitorSandbox();

    asVisitor($a);
    foreach ($b['users'] as $user) {
        $this->post(route('demo.enter', $user))->assertNotFound();
    }
    $this->post(route('demo.enter', $a['users']['nurse']))->assertRedirect(route('cases.show', $a['case']));

    // A guest with no sandbox session cannot enter any sandbox identity either.
    test()->flushSession();
    app('auth')->forgetGuards();
    $this->post(route('demo.enter', $a['users']['radiologist']))->assertNotFound();
});

it('isolates two visitors of the same institution across every case surface', function () {
    $a = newVisitorSandbox();
    $b = newVisitorSandbox();
    $aNurse = $a['users']['nurse'];
    $bCase = $b['case'];

    // Direct URLs and API calls on B's case, as A's sandbox staff.
    foreach (['nurse', 'technologist', 'radiologist'] as $role) {
        $this->actingAs($a['users'][$role])->get(route('cases.show', $bCase))->assertForbidden();
        $this->actingAs($a['users'][$role])->postJson(route('agent.start', $bCase), ['message' => 'hi'])->assertForbidden();
    }
    act($aNurse, $bCase, 'start_nursing_review')->assertForbidden();
    staffFacts($aNurse, $bCase, [['key' => 'diabetes', 'value' => 'yes']])->assertForbidden();
    // B's patient answers stay B's.
    patientAnswers($a['users']['patient'], $bCase, [['key' => 'diabetes', 'value' => 'no']])->assertForbidden();
    $this->actingAs($a['users']['patient'])->get(route('patient.case', $bCase))->assertForbidden();

    // Worklists: each sandbox team sees only its own case; fixed staff never see sandbox cases.
    $ids = fn ($p) => collect($p['queue'])->merge($p['others'])->merge($p['completed'])->pluck('id');
    $resp = $this->actingAs($aNurse)->get(route('worklist'))->viewData('page')['props'];
    expect($ids($resp)->all())->toContain($a['case']->id)->not->toContain($bCase->id);
    expect($ids($resp)->diff([$a['case']->id])->all())->toBe([]); // no seeded or foreign cases either

    $fixed = $this->actingAs(demoUser('demo-sp', 'nurse'))->get(route('worklist'))->viewData('page')['props'];
    expect($ids($fixed)->intersect([$a['case']->id, $bCase->id])->all())->toBe([]);
    $this->actingAs(demoUser('demo-sp', 'nurse'))->get(route('cases.show', $bCase))->assertForbidden();

    // Agent runs: B's run cannot be stepped by A.
    $run = AgentRun::create(['imaging_case_id' => $bCase->id, 'user_id' => $b['users']['patient']->id, 'role' => 'patient', 'channel' => 'patient', 'mode' => 'offline', 'status' => 'running']);
    $this->actingAs($a['users']['patient'])->postJson(route('agent.step', $run))->assertNotFound();
});

it('does not let a visitor redeem another sandbox\'s passport', function () {
    $a = newVisitorSandbox();
    $b = newVisitorSandbox();
    $issued = app(PassportService::class)->issue($b['case'], $b['users']['patient']);

    $this->actingAs($a['users']['nurse'])->post(route('passport.redeem'), ['code' => $issued['code']])->assertSessionHas('error');
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('passport.redeem'), ['code' => $issued['code']])->assertSessionHas('error');
    expect($issued['model']->refresh()->redeemed_at)->toBeNull();

    $this->actingAs($b['users']['nurse'])->post(route('passport.redeem'), ['code' => $issued['code']])->assertRedirect(route('cases.show', $b['case']));
});

it('keeps FHIR imports inside the importing nurse\'s sandbox', function () {
    config(['radcentria.siim.api_key' => null]);
    $a = newVisitorSandbox();
    $b = newVisitorSandbox();

    $this->actingAs($a['users']['nurse'])->post(route('fhir.import'), ['fhir_id' => 'offline-fixture-1', 'source' => 'fixture'])->assertRedirect();
    $imported = ImagingCase::where('scenario', 'fhir')->latest('id')->firstOrFail();
    expect($imported->sandbox_key)->toBe($a['key'])->and($imported->assigned_nurse_id)->toBe($a['users']['nurse']->id);
    $this->actingAs($b['users']['nurse'])->get(route('cases.show', $imported))->assertForbidden();
});

it('builds the judge guide from the visitor\'s own sandbox team', function () {
    $a = newVisitorSandbox();
    asVisitor($a);
    $this->get('/')->assertInertia(fn ($p) => $p->where('demoGuide.caseId', $a['case']->id)
        ->where('demoGuide.steps', fn ($steps) => collect($steps)->filter(fn ($s) => in_array($s['role'], ['nurse', 'technologist', 'radiologist'], true))
            ->every(fn ($s) => in_array($s['userId'], $a['users']->pluck('id')->all(), true))));
});

it('keeps shared demo identities read-only (no renaming or deleting)', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->patch(route('profile.update'), ['name' => 'Defaced', 'email' => $nurse->email])->assertForbidden();
    $this->actingAs($nurse)->delete(route('profile.destroy'), ['password' => 'x'])->assertForbidden();
    expect($nurse->refresh()->name)->toBe('Carla Lima');
});

/** 1.1 — no destructive reset over HTTP. */
it('exposes no web route that resets the demo database', function () {
    $admin = demoUser('demo-sp', 'admin');
    $before = ImagingCase::count();

    $this->actingAs($admin)->post('/admin/demo-reset')->assertNotFound();
    $this->actingAs($admin)->get('/admin/demo-reset')->assertNotFound();
    foreach (['nurse', 'technologist', 'radiologist', 'patient'] as $role) {
        expect($this->actingAs(demoUser('demo-sp', $role))->post('/admin/demo-reset')->status())->toBeIn([403, 404]);
    }
    expect(ImagingCase::count())->toBe($before);
    expect(collect(app('router')->getRoutes()->getRoutes())->map->uri()->filter(fn ($u) => str_contains($u, 'reset') && ! str_contains($u, 'password'))->all())->toBe([]);

    // The SSH-only artisan command still exists.
    expect(array_key_exists('demo:reset', Artisan::all()))->toBeTrue();
});
