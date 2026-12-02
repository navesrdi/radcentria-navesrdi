<?php

use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\CaseState;
use App\Models\CareTask;
use App\Models\ImagingCase;
use App\Models\User;

beforeEach(fn () => seedDemo());

function s5Patient(ImagingCase $case): User
{
    return User::find($case->patient->user_id);
}

it('gives the patient portal a greeting, grouped questions with explanations and no technical metadata', function () {
    $case = scenarioCase('demo-sp', 'hero');
    $this->actingAs(s5Patient($case))->get(route('patient.case', $case))->assertOk()->assertInertia(fn ($p) => $p
        ->component('patient/case')
        ->where('case.firstName', explode(' ', $case->patient->name)[0])
        ->where('case.modality', 'CT')
        ->where('questions.0.group', 'Allergic-like reactions')
        ->has('questions.0.groupLabel')
        ->has('learnMore')
        ->missing('prep') // the long bibliographic cards are no longer part of the patient's usual view
        ->where('postExamTask', null));
});

it('records an urgent alert in one press and confirms it only after it exists, without assuming a country', function () {
    $case = scenarioCase('demo-sp', 'hero');
    $this->actingAs(s5Patient($case))->post(route('patient.urgent', $case))
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'Alert recorded and visible') && ! str_contains($m, '911') && ! str_contains($m, '192'));
    expect($case->urgentAlerts()->where('status', 'OPEN')->count())->toBe(1);
});

it('turns symptoms reported after a closed case into a post-exam task with an owner and human resolution', function () {
    $case = scenarioCase('demo-sp', 'hero');
    ImagingCase::where('id', $case->id)->update(['state' => CaseState::Complete->value]);
    $before = $case->refresh()->version;

    $this->actingAs(s5Patient($case))->post(route('patient.urgent', $case))
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'as a task for your care team') && str_contains($m, 'not monitored continuously'));
    $task = CareTask::where('imaging_case_id', $case->id)->firstOrFail();
    expect($task->status)->toBe('OPEN')->and($task->assignee_role)->toBe('nurse')
        ->and($case->refresh()->version)->toBe($before) // the closed case itself is unchanged
        ->and($case->urgentAlerts()->count())->toBe(0);
    // Idempotent while open.
    $this->actingAs(s5Patient($case))->post(route('patient.urgent', $case));
    expect(CareTask::where('imaging_case_id', $case->id)->count())->toBe(1);

    // Visible in the nurse's queue; a technologist cannot resolve; another sandbox cannot see it.
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->get(route('worklist'))->assertInertia(fn ($p) => $p->where('careTasks.0.id', $task->id)->where('careTasks.0.status', 'OPEN'));
    $this->actingAs(demoUser('demo-sp', 'technologist'))->post(route('care-tasks.resolve', $task), ['resolution' => 'looks fine'])->assertForbidden();
    $this->actingAs($nurse)->post(route('care-tasks.resolve', $task), ['resolution' => ''])->assertSessionHasErrors('resolution');
    $this->actingAs($nurse)->post(route('care-tasks.resolve', $task), ['resolution' => 'Called the patient (simulated); advised to seek care.'])->assertSessionHas('success');
    expect($task->refresh()->status)->toBe('RESOLVED')->and($task->resolved_by)->toBe($nurse->id);
    $this->actingAs($nurse)->post(route('care-tasks.resolve', $task), ['resolution' => 'again please'])->assertSessionHas('error');
    $this->actingAs(s5Patient($case))->get(route('patient.case', $case))->assertInertia(fn ($p) => $p->where('postExamTask.status', 'RESOLVED'));
});

it('puts urgent cases first before any page limit, shows who acts next and never suggests a blocked action', function () {
    $case = scenarioCase('demo-sp', 'worked_example'); // ESCALATED
    app(UrgencyService::class)->raise($case, null, 'staff', 'test');
    // Make it the oldest case: it would fall outside an "updated_at desc" limit.
    ImagingCase::where('id', $case->id)->update(['updated_at' => now()->subYears(5)]);
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->get(route('worklist'))->assertInertia(function ($p) use ($case) {
        $rows = collect($p->toArray()['props']['queue'])->merge($p->toArray()['props']['others']);
        $row = $rows->firstWhere('id', $case->id);
        expect($row)->not->toBeNull()->and($row['urgent'])->toBeTrue()->and($row['owner'])->toContain('Radiologist');
        foreach ($rows as $r) {
            expect($r['nextAction'] === null || $r['nextActionBlocked'] === null)->toBeTrue();
        }

        return $p;
    });
});
