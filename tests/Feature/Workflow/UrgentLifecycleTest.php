<?php

use App\Domain\Demo\ScenarioFactory;
use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowPolicy;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\Protocol;
use App\Models\UrgentAlert;
use App\Models\User;

beforeEach(fn () => seedDemo());

/** Routine case (submitted pre-screening) with an alert raised by the patient's button. */
function urgentCase(string $slug): array
{
    $case = scenarioCase($slug, 'routine');
    $alert = app(UrgencyService::class)->raise($case, demoUser($slug, 'patient'), 'patient_button');

    return [$case->refresh(), $alert];
}

function urgentStep($test, $user, ImagingCase $case, UrgentAlert $alert, string $step, array $data = [])
{
    $case->refresh();

    return $test->actingAs($user)->post(route('urgent.step', [$case, $alert->id, $step]), $data + ['version' => $case->version]);
}

it('takes an alert through acknowledge → assessment → physician review → resolution when the institution lets nursing resolve; the routine path then resumes with every other check intact', function () {
    allowNurseUrgentResolution('demo-sp'); // institutional option: nurse or radiologist resolves after assessment
    [$case, $alert] = urgentCase('demo-sp');
    $nurse = demoUser('demo-sp', 'nurse');
    act($nurse, $case, 'start_nursing_review')->assertSessionMissing('error');

    urgentStep($this, $nurse, $case, $alert, 'acknowledge')->assertSessionHas('success');
    expect($alert->refresh()->stage)->toBe('acknowledged')->and($alert->status)->toBe('OPEN');
    // Acknowledging again is refused; acknowledging never resolves.
    urgentStep($this, $nurse, $case, $alert, 'acknowledge')->assertSessionHas('error');
    act($nurse, $case, 'complete_nursing_review')->assertSessionHas('error', fn ($e) => str_contains($e, 'urgent'));

    // Resolution needs a documented assessment first.
    act($nurse, $case, 'resolve_urgent_alert', ['reason' => 'Fine.'])->assertSessionHas('error', fn ($e) => str_contains($e, 'assessment'));
    urgentStep($this, $nurse, $case, $alert, 'assess', ['assessment' => 'Seen in person', 'action_taken' => ''])->assertSessionHas('error');
    urgentStep($this, $nurse, $case, $alert, 'assess', ['assessment' => 'Seen in person: breathing normal (simulated).', 'action_taken' => 'Observed 15 min (simulated).'])->assertSessionHas('success');
    urgentStep($this, $nurse, $case, $alert, 'refer', ['question' => 'Can the exam proceed? (simulated)'])->assertSessionHas('success');
    expect($alert->refresh()->stage)->toBe('referred')->and($alert->status)->toBe('OPEN');

    act($nurse, $case, 'resolve_urgent_alert', ['reason' => 'Assessed; symptoms resolved; radiologist informed (simulated).'])->assertSessionMissing('error');
    $alert->refresh();
    expect($alert->status)->toBe('RESOLVED')->and($alert->stage)->toBe('resolved')->and($alert->resolver_role)->toBe('nurse')
        ->and($alert->events()->pluck('kind')->all())->toBe(['raised', 'acknowledged', 'assessment', 'referred', 'resolved'])
        ->and($alert->events()->where('kind', 'assessment')->first()->user_id)->toBe($nurse->id)
        ->and(app(UrgencyService::class)->isActive($case->refresh()))->toBeFalse();

    // Resolution is not a clearance: patient answers still need validation before routing onward.
    act($nurse, $case, 'complete_nursing_review')->assertSessionHas('error', fn ($e) => str_contains($e, 'Validate'));
    expect($case->refresh()->state)->toBe(CaseState::NursingReview);
});

it('requires a physician to resolve by default; nursing documents and refers, the radiologist resolves', function () {
    [$case, $alert] = urgentCase('demo-us');
    $nurse = demoUser('demo-us', 'nurse');
    $rad = demoUser('demo-us', 'radiologist');

    urgentStep($this, $nurse, $case, $alert, 'acknowledge')->assertSessionHas('success');
    urgentStep($this, $nurse, $case, $alert, 'assess', ['assessment' => 'Nausea only (simulated).', 'action_taken' => 'Observed (simulated).'])->assertSessionHas('success');
    act($nurse, $case, 'resolve_urgent_alert', ['reason' => 'ok'])->assertForbidden();
    $this->actingAs($nurse)->get(route('cases.show', $case))->assertInertia(fn ($p) => $p
        ->where('urgent.can.resolve', false)->where('urgent.can.refer', true)->where('urgent.resolverRoles', ['radiologist']));
    urgentStep($this, $nurse, $case, $alert, 'refer', ['question' => 'Please review (simulated).'])->assertSessionHas('success');

    // The referred case is in the radiologist's queue with an explicit task.
    $this->actingAs($rad)->get(route('worklist'))->assertInertia(fn ($p) => $p->where('queue', fn ($q) => collect($q)->contains(
        fn ($r) => $r['id'] === $case->id && $r['nextAction'] === 'Physician review requested: urgent alert')));
    act($rad, $case, 'resolve_urgent_alert', ['reason' => 'Reviewed with nursing; can proceed when other checks are complete (simulated).'])->assertSessionMissing('error');
    expect($alert->refresh()->resolver_role)->toBe('radiologist');
});

it('refuses lifecycle steps to unauthorized roles, other sandboxes and stale versions', function () {
    [$case, $alert] = urgentCase('demo-sp');
    urgentStep($this, demoUser('demo-sp', 'patient'), $case, $alert, 'acknowledge')->assertForbidden();
    urgentStep($this, demoUser('demo-sp', 'admin'), $case, $alert, 'acknowledge')->assertForbidden();
    urgentStep($this, demoUser('demo-sp', 'technologist'), $case, $alert, 'assess', ['assessment' => 'x', 'action_taken' => 'y'])->assertForbidden();
    urgentStep($this, demoUser('demo-us', 'nurse'), $case, $alert, 'acknowledge')->assertForbidden();
    act(demoUser('demo-sp', 'technologist'), $case, 'resolve_urgent_alert', ['reason' => 'x'])->assertForbidden();

    // Another visitor's sandbox nurse cannot touch this case.
    $this->post(route('demo.sandbox'), ['institution_id' => Institution::where('slug', 'demo-sp')->value('id')]);
    $sandboxNurse = User::where('email', 'like', 'sandbox-%')->where('role', 'nurse')->latest('id')->first();
    urgentStep($this, $sandboxNurse, $case, $alert, 'acknowledge')->assertForbidden();

    // Stale version: refused, nothing recorded.
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('urgent.step', [$case, $alert->id, 'acknowledge']), ['version' => $case->version - 1])
        ->assertSessionHas('error');
    expect($alert->refresh()->stage)->toBe('registered');
});

it('keeps other blockers after resolution, never allows acquisition while active, and opens a new independent alert when symptoms recur', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $case = app(ScenarioFactory::class)->nurseValidate($case, 0.9);
    $tech = demoUser('demo-sp', 'technologist');
    $nurse = demoUser('demo-sp', 'nurse');
    $rad = caseRadiologist($case);
    $iv = Protocol::where('institution_id', $case->institution_id)->where('code', 'CT-AP-IV')->value('id');
    $alert = app(UrgencyService::class)->raise($case, null, 'staff', 'Unwell in the waiting room');
    act($tech, $case, 'select_protocol', ['protocol_id' => $iv])->assertForbidden();
    act($rad, $case, 'select_protocol', ['protocol_id' => $iv, 'reason' => 'Routine assignment (synthetic).'])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'urgent'));
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');

    urgentStep($this, $nurse, $case, $alert, 'assess', ['assessment' => 'Vasovagal episode (simulated).', 'action_taken' => 'Rested (simulated).']);
    act($rad, $case, 'resolve_urgent_alert', ['reason' => 'Recovered (simulated).'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::ProtocolReview)->and($case->protocol_id)->toBeNull();
    // Resolution is not an authorization: the technologist still cannot confirm or acquire.
    act($tech, $case, 'confirm_safety_check')->assertSessionHas('error');
    act($tech, $case, 'record_acquisition')->assertSessionHas('error');

    $again = app(UrgencyService::class)->raise($case->refresh(), demoUser('demo-sp', 'patient'), 'patient_button');
    expect($again->id)->not->toBe($alert->id)->and($again->stage)->toBe('registered')
        ->and($case->urgentAlerts()->count())->toBe(2)
        ->and($alert->refresh()->status)->toBe('RESOLVED');
    urgentStep($this, $nurse, $case, $alert, 'acknowledge')->assertSessionHas('error'); // the resolved one stays closed
});

it('manages urgency only through the alert panel, not by editing the fact', function () {
    [$case] = urgentCase('demo-sp');
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('cases.facts', $case), [
        'version' => $case->version, 'items' => [['key' => 'urgent_symptoms', 'value' => 'no']],
    ])->assertSessionHas('error');
    expect(app(UrgencyService::class)->isActive($case->refresh()))->toBeTrue();
});

it('keeps nurse resolution for cases pinned before the urgent-resolution policy existed', function () {
    [$case, $alert] = urgentCase('demo-us');
    $snap = $case->policy_snapshot;
    unset($snap['settings']['urgent_resolution']);
    $case->forceFill(['policy_snapshot' => $snap])->save();
    $nurse = demoUser('demo-us', 'nurse');
    urgentStep($this, $nurse, $case, $alert, 'assess', ['assessment' => 'ok (simulated)', 'action_taken' => 'ok (simulated)']);
    act($nurse, $case->refresh(), 'resolve_urgent_alert', ['reason' => 'Assessed (simulated).'])->assertSessionMissing('error');
});

it('lets a sandbox admin choose who resolves urgent alerts, privately, without disabling the guard', function () {
    $this->post(route('demo.sandbox'), ['institution_id' => Institution::where('slug', 'demo-sp')->value('id')]);
    $case = ImagingCase::where('is_sandbox', true)->latest('id')->first();
    $admin = User::where('sandbox_key', $case->sandbox_key)->where('role', 'admin')->first()
        ?? User::where('institution_id', $case->institution_id)->where('role', 'admin')->whereNull('sandbox_key')->first();
    $this->actingAs($admin)->put(route('admin.settings'), [
        'nursing_verification_required' => true, 'protocol_assignment_actor' => 'radiologist', 'physician_review_trigger' => 'any_flag',
        'review_flags' => [], 'urgent_resolution' => 'nurse_or_radiologist',
    ])->assertSessionHasNoErrors();
    if ($admin->sandbox_key) {
        expect(WorkflowPolicy::for($case->refresh())->urgentResolverRoles())->toBe(['nurse', 'radiologist']);
    }
    // The shared institution keeps its own policy (default: a physician resolves).
    expect(WorkflowPolicy::for(scenarioCase('demo-sp', 'routine'))->urgentResolverRoles())->toBe(['radiologist']);
    $this->actingAs($admin)->put(route('admin.settings'), [
        'nursing_verification_required' => true, 'protocol_assignment_actor' => 'radiologist', 'physician_review_trigger' => 'any_flag',
        'review_flags' => [], 'urgent_resolution' => 'nobody',
    ])->assertSessionHasErrors('urgent_resolution');
});
