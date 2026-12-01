<?php

use App\Domain\Demo\ScenarioFactory;
use App\Models\AuditEvent;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\QrToken;
use App\Models\User;

beforeEach(fn () => seedDemo());

/** Start a sandbox as the patient and return [case, sandbox users by role]. */
function rsSandbox($test, string $slug = 'demo-sp'): array
{
    $test->post(route('demo.sandbox'), ['institution_id' => Institution::where('slug', $slug)->value('id')])->assertRedirect();
    $case = ImagingCase::where('scenario', 'sandbox')->latest('id')->firstOrFail();
    $users = User::where('sandbox_key', $case->sandbox_key)->get()->keyBy(fn ($u) => $u->role->value);

    return [$case, $users];
}

it('switches through every role of the same sandbox in both presets, keeping the case, and back again', function () {
    foreach (['demo-sp', 'demo-us'] as $slug) {
        [$case, $u] = rsSandbox($this, $slug);
        foreach (['nurse', 'technologist', 'radiologist', 'patient', 'radiologist', 'technologist', 'nurse', 'patient', 'admin'] as $role) {
            $r = $this->post(route('demo.enter', $u[$role]), ['case_id' => $case->id]);
            $to = $r->headers->get('Location');
            $this->followingRedirects()->get($to)->assertOk(); // the role's view (case page for clinical staff), never Forbidden
            if (in_array($role, ['nurse', 'technologist', 'radiologist'], true)) {
                expect($to)->toEndWith('/cases/'.$case->id);
            }
            expect(auth()->id())->toBe($u[$role]->id);
        }
        $this->get('/')->assertOk(); // refresh-equivalent: still the same sandbox
        expect(session('sandbox_key'))->toBe($case->sandbox_key);
    }
});

it('moves a stale tab of the previous role to the current view instead of a Forbidden dead end', function () {
    [$case, $u] = rsSandbox($this);
    $this->post(route('demo.enter', $u['nurse']), ['case_id' => $case->id]);
    // The patient tab keeps polling its page with the (now nurse) session.
    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia\Inertia::getVersion(), 'X-Inertia-Partial-Data' => 'case', 'X-Inertia-Partial-Component' => 'patient/case'])
        ->get(route('patient.case', $case))->assertStatus(409)->assertHeader('X-Inertia-Location', route('worklist').'?notice=role-switched');
    $this->flushHeaders()->get(route('worklist').'?notice=role-switched')->assertInertia(fn ($p) => $p->where('flash.error', fn ($m) => str_contains($m, 'another role')));
    // A full page load (Back button) is still 403, with a useful page and none of the patient's data.
    $r = $this->flushHeaders()->get(route('patient.case', $case))->assertForbidden();
    $r->assertInertia(fn ($p) => $p->component('forbidden')->where('isDemo', true)->missing('questions')->missing('case'));
});

it('keeps another visitor\'s sandbox case forbidden after any switch, and JSON calls keep a plain 403', function () {
    [$caseA] = rsSandbox($this);
    $this->post(route('logout'));
    [, $uB] = rsSandbox($this);
    $this->post(route('demo.enter', $uB['nurse']));
    $this->get(route('cases.show', $caseA))->assertForbidden()->assertInertia(fn ($p) => $p->component('forbidden')->missing('case'));
    $this->postJson(route('agent.start', $caseA), ['message' => 'hi'])->assertForbidden();
    // A sandbox identity cannot be entered from another visitor's session (404, no probing).
    $other = User::where('sandbox_key', $caseA->sandbox_key)->where('role', 'nurse')->first();
    $this->post(route('demo.enter', $other))->assertNotFound();
});

it('asks to start again after the session expired instead of failing silently', function () {
    [$case, $u] = rsSandbox($this);
    $this->flushSession();
    auth()->guard('web')->logout();
    $this->post(route('demo.enter', $u['nurse']))->assertNotFound(); // sandbox key gone: cannot be reused
    $this->get(route('cases.show', $case))->assertRedirect(route('login'));
});

it('lets the sandbox nurse import the patient passport in one click, only in the authorized sandbox, once', function () {
    [$case, $u] = rsSandbox($this);
    // No passport before submission: a clear way back, nothing completed artificially.
    $this->post(route('demo.enter', $u['nurse']));
    $this->get(route('passport.scan'))->assertInertia(fn ($p) => $p->where('handoff.status', 'none'));
    $this->post(route('passport.handoff'))->assertRedirect(route('passport.scan'))->assertSessionHas('error');
    expect($case->refresh()->state->value)->toBe('DRAFT');

    // The patient submits (real endpoints) → a passport is issued.
    $this->post(route('demo.enter', $u['patient']));
    patientAnswers($u['patient'], $case, ScenarioFactory::routineAnswers($case->patient->sex))->assertSessionMissing('error');
    act($u['patient'], $case, 'submit_intake')->assertSessionMissing('error');

    // Visitor B's nurse can never import A's passport.
    $sessionA = session()->all();
    $this->post(route('logout'));
    [, $uB] = rsSandbox($this);
    $this->post(route('demo.enter', $uB['nurse']));
    $this->post(route('passport.handoff'))->assertSessionHas('error');
    expect(QrToken::where('imaging_case_id', $case->id)->whereNotNull('redeemed_at')->exists())->toBeFalse();

    // Back to visitor A's session: one click, single use, nursing review started, no token anywhere.
    $this->flushSession();
    $this->withSession(array_intersect_key($sessionA, array_flip(['sandbox_key', 'sandbox_case_id', 'sandbox_institution_id'])));
    $this->post(route('demo.enter', $u['nurse']));
    $this->get(route('passport.scan'))->assertInertia(fn ($p) => $p->where('handoff.status', 'active')->missing('handoff.token'));
    $this->post(route('passport.handoff'))->assertRedirect(route('cases.show', $case));
    expect($case->refresh()->state->value)->toBe('NURSING_REVIEW');
    $this->post(route('passport.handoff'))->assertSessionHas('error');
    expect(AuditEvent::where('imaging_case_id', $case->id)->where('event_type', 'passport.redeemed')->count())->toBe(1);

    // Never outside demo mode or for other roles.
    $this->post(route('demo.enter', $u['technologist']));
    $this->post(route('passport.handoff'))->assertSessionHas('error', fn ($e) => str_contains($e, 'only available to the nurse'));
    expect(AuditEvent::where('imaging_case_id', $case->id)->where('event_type', 'passport.redeemed')->count())->toBe(1);
});
