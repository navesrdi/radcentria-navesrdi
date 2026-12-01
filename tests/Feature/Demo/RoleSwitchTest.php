<?php

use App\Models\ImagingCase;
use App\Models\Institution;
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
