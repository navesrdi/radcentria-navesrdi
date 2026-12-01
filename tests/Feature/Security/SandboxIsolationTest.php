<?php

use App\Domain\Demo\ScenarioFactory;
use App\Domain\Passport\PassportService;
use App\Domain\Workflow\WorkflowPolicy;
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

    expect($a['users']->keys()->sort()->values()->all())->toBe(['admin', 'nurse', 'patient', 'radiologist', 'technologist']);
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
        ->has('sandbox.users', 5)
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

/** Sprint 4.0 · 1.1 — admin toggles in DEMO_MODE never leak across sandboxes. */
it('keeps sandbox admin toggles private to that sandbox', function () {
    $a = newVisitorSandbox();
    $b = newVisitorSandbox();
    $institution = $a['case']->institution;
    $before = $institution->settings;

    $toggles = ['nursing_verification_required' => false, 'protocol_assignment_actor' => 'radiologist', 'physician_review_trigger' => 'any_flag', 'review_flags' => []];
    $this->actingAs($a['users']['admin'])->put(route('admin.settings'), $toggles)->assertSessionMissing('error')->assertSessionHas('success');

    // The institution row and visitor B are untouched; only A's sandbox policy changes.
    expect($institution->refresh()->settings)->toBe($before);
    // Sprint 5: the change is applied explicitly to A's active case (new pinned policy version), never to B's.
    expect(WorkflowPolicy::for($a['case']->refresh())->nursingRequired())->toBeFalse()
        ->and(WorkflowPolicy::for($a['case'])->protocolActor()->value)->toBe('radiologist')
        ->and($a['case']->policy_version)->toBe(2)
        ->and($b['case']->refresh()->policy_version)->toBe(1)
        ->and(WorkflowPolicy::for($b['case'])->nursingRequired())->toBeTrue()
        ->and(WorkflowPolicy::for(scenarioCase('demo-sp', 'hero'))->nursingRequired())->toBeTrue();

    // B's admin sees B's own (default) policy, not A's.
    $this->actingAs($b['users']['admin'])->get(route('admin.index'))->assertInertia(fn ($p) => $p
        ->where('scope', 'sandbox')->where('readOnly', false)->where('policy.nursing_verification_required', true));

    // Routing really follows the sandbox policy: A's submitted intake skips nursing, B's does not.
    $patientA = $a['users']['patient'];
    patientAnswers($patientA, $a['case'], ScenarioFactory::heroAnswers($a['case']->patient->sex))->assertSessionMissing('error');
    act($patientA, $a['case'], 'submit_intake')->assertSessionMissing('error');
    expect($a['case']->refresh()->state->value)->toBe('PROTOCOL_REVIEW');
    $patientB = $b['users']['patient'];
    patientAnswers($patientB, $b['case'], ScenarioFactory::heroAnswers($b['case']->patient->sex))->assertSessionMissing('error');
    act($patientB, $b['case'], 'submit_intake')->assertSessionMissing('error');
    expect($b['case']->refresh()->state->value)->toBe('INTAKE_SUBMITTED');
});

it('makes the shared demo admin read-only in DEMO_MODE', function () {
    $admin = demoUser('demo-sp', 'admin');
    $institution = $admin->institution;
    $before = $institution->settings;

    $this->actingAs($admin)->get(route('admin.index'))->assertInertia(fn ($p) => $p->where('readOnly', true)->where('scope', 'institution'));
    $this->actingAs($admin)->put(route('admin.settings'), ['nursing_verification_required' => false, 'protocol_assignment_actor' => 'radiologist', 'physician_review_trigger' => 'any_flag', 'review_flags' => []])
        ->assertSessionHas('error');
    expect($institution->refresh()->settings)->toBe($before);
});

it('scopes the admin audit log to the admin\'s own sandbox', function () {
    $a = newVisitorSandbox();
    $b = newVisitorSandbox();
    $audit = fn ($user) => collect($this->actingAs($user)->get(route('admin.index'))->viewData('page')['props']['audit']);

    $aAudit = $audit($a['users']['admin']);
    expect($aAudit->pluck('caseId')->filter()->unique()->values()->all())->toBe([$a['case']->id]);
    expect($audit($b['users']['admin'])->pluck('caseId')->filter()->unique()->values()->all())->toBe([$b['case']->id]);
    // The shared admin never sees sandbox events.
    expect($audit(demoUser('demo-sp', 'admin'))->pluck('caseId')->filter()->intersect([$a['case']->id, $b['case']->id])->all())->toBe([]);
});

it('never lets a sandbox admin reach clinical records', function () {
    $a = newVisitorSandbox();
    $this->actingAs($a['users']['admin'])->get(route('cases.show', $a['case']))->assertForbidden();
    $this->actingAs($a['users']['admin'])->get(route('worklist'))->assertForbidden();
    $this->actingAs($a['users']['admin'])->post(route('passport.redeem'), ['code' => 'RC-AAAAA-BBBBB'])->assertForbidden();
});

/** Sprint 4.0 · 1.3 — opening a passport link (GET) never consumes it. */
it('never consumes a passport on GET; staff confirm with an authenticated POST', function () {
    $a = newVisitorSandbox();
    $issued = app(PassportService::class)->issue($a['case'], $a['users']['patient']);
    $nurse = $a['users']['nurse'];

    $this->actingAs($nurse)->get(route('passport.open', $issued['token']))->assertOk()
        ->assertInertia(fn ($p) => $p->component('staff/passport-confirm')->where('token', $issued['token']))
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
    $this->actingAs($nurse)->get(route('passport.open', $issued['token']))->assertOk(); // prefetch / reload: still unused
    expect($issued['model']->refresh()->redeemed_at)->toBeNull();

    // Another visitor's nurse opening the link learns nothing and consumes nothing.
    $b = newVisitorSandbox();
    $this->actingAs($b['users']['nurse'])->post(route('passport.redeem'), ['token' => $issued['token']])->assertSessionHas('error');
    expect($issued['model']->refresh()->redeemed_at)->toBeNull();

    $this->actingAs($nurse)->post(route('passport.redeem'), ['token' => $issued['token']])->assertRedirect(route('cases.show', $a['case']));
    expect($issued['model']->refresh()->redeemed_by)->toBe($nurse->id);
    // Replay is denied.
    $this->actingAs($nurse)->post(route('passport.redeem'), ['token' => $issued['token']])->assertRedirect(route('passport.scan'))->assertSessionHas('error');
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
