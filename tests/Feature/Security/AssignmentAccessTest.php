<?php

use App\Domain\Demo\ScenarioFactory;
use App\Domain\Orders\OrderService;
use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\CaseState;
use App\Enums\Role;
use App\Models\CareTask;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\User;

/*
 * Release-candidate audit A5: linked orders and post-exam tasks follow exactly the case's access policy (institution,
 * sandbox, role and assignment). Denials reveal no clinical data. Cross-sandbox checks stay in place.
 */

beforeEach(fn () => seedDemo());

/** Another professional of the same institution and sandbox (same role), not assigned to the case. */
function rcColleague(string $slug, string $role): User
{
    $ref = demoUser($slug, $role);

    $u = new User;
    $u->forceFill([
        'name' => 'Synthetic Colleague '.$role, 'email' => 'colleague-'.$role.'-'.$slug.'@example.test', 'password' => bcrypt('x'),
        'role' => $role, 'institution_id' => $ref->institution_id, 'sandbox_key' => $ref->sandbox_key, 'is_demo' => true, 'email_verified_at' => now(),
    ])->save();

    return $u;
}

function rcLinkedOrder(ImagingCase $case): ImagingOrder
{
    $nurse = demoUser('demo-sp', 'nurse');
    $svc = app(OrderService::class);
    $o = $svc->create($nurse->institution, $case->sandbox_key, $nurse, 'free_text', 'CT abdomen and pelvis with IV contrast. Indication: follow-up of abdominal pain.');

    return $svc->link($o, $nurse, $case, $o->version);
}

it('applies the case assignment to linked orders: list, detail, amendment, verification, decisions and reconciliation', function () {
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
    ImagingCase::where('id', $case->id)->update(['assigned_nurse_id' => demoUser('demo-sp', 'nurse')->id]);
    $o = rcLinkedOrder($case->refresh());
    $other = rcColleague('demo-sp', 'nurse');

    $this->actingAs($other)->get(route('orders.index'))->assertInertia(fn ($p) => $p->where('orders', fn ($list) => ! collect($list)->contains('id', $o->id)));
    $res = $this->actingAs($other)->getJson(route('orders.show', $o));
    $res->assertForbidden();
    expect($res->getContent())->not->toContain('abdominal pain')->not->toContain($case->reference);
    $this->actingAs($other)->post(route('orders.amend', $o), ['text' => 'CT head.', 'version' => $o->version])->assertForbidden();
    $this->actingAs($other)->post(route('orders.verify', $o), ['field' => 'priority', 'value' => 'urgent', 'version' => $o->version])->assertForbidden();
    $this->actingAs($other)->post(route('orders.decide', $o), ['action' => 'cancel', 'note' => 'x', 'version' => $o->version])->assertForbidden();
    expect($o->refresh()->status)->not->toBe('cancelled');

    // The assigned nurse keeps access; an unlinked order stays an institution-level intake item.
    $this->actingAs(demoUser('demo-sp', 'nurse'))->get(route('orders.show', $o))->assertOk();
    $free = app(OrderService::class)->create($other->institution, null, $other, 'free_text', 'MRI brain. Indication: headache.');
    $this->actingAs($other)->get(route('orders.show', $free))->assertOk();

    // A radiologist assigned elsewhere cannot reconcile the order of a case they cannot see.
    ImagingCase::where('id', $case->id)->update(['assigned_radiologist_id' => demoUser('demo-sp', 'radiologist')->id]);
    $this->actingAs(rcColleague('demo-sp', 'radiologist'))->post(route('orders.case-reviewed', $o), ['note' => 'x', 'version' => $o->version])->assertForbidden();
});

it('loses access to orders when the professional loses the case assignment', function () {
    $case = app(ScenarioFactory::class)->nurseValidate(scenarioCase('demo-sp', 'routine'), 0.9);
    $o = rcLinkedOrder($case);
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->get(route('orders.show', $o))->assertOk();
    ImagingCase::where('id', $case->id)->update(['assigned_nurse_id' => rcColleague('demo-sp', 'nurse')->id]);
    $page = $this->actingAs($nurse)->get(route('orders.show', $o)); // never the order: 403 or a redirect home
    expect($page->status())->toBeIn([302, 403])->and($page->getContent())->not->toContain('abdominal pain');
    $this->actingAs($nurse)->getJson(route('orders.show', $o))->assertForbidden();
});

it('applies the case assignment to post-exam care tasks (listing and resolution) and keeps the sandbox boundary', function () {
    $case = scenarioCase('demo-sp', 'routine');
    ImagingCase::where('id', $case->id)->update(['state' => CaseState::Complete->value, 'assigned_nurse_id' => demoUser('demo-sp', 'nurse')->id]);
    $task = app(UrgencyService::class)->raise($case->refresh(), demoUser('demo-sp', 'patient'), 'patient_button', 'Dizzy since the exam (synthetic).');
    expect($task)->toBeInstanceOf(CareTask::class);
    $other = rcColleague('demo-sp', 'nurse');

    $this->actingAs($other)->get(route('worklist'))->assertInertia(fn ($p) => $p->where('careTasks', fn ($l) => ! collect($l)->contains('id', $task->id)));
    $this->actingAs($other)->post(route('care-tasks.resolve', $task), ['resolution' => 'Called the patient (synthetic).'])->assertNotFound();
    expect($task->refresh()->status)->toBe('OPEN');

    $this->actingAs(demoUser('demo-us', 'nurse'))->post(route('care-tasks.resolve', $task), ['resolution' => 'Called the patient (synthetic).'])->assertNotFound();
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('care-tasks.resolve', $task), ['resolution' => 'Called the patient back (synthetic).'])->assertSessionHas('success');
    expect($task->refresh()->status)->toBe('RESOLVED');
    expect(Role::Nurse->isStaff())->toBeTrue();
});
