<?php

use App\Domain\Demo\ScenarioFactory;
use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\CaseState;
use App\Models\ImagingCase;
use App\Models\UrgentAlert;

require_once __DIR__.'/../../Support/race.php';

/*
 * Release-candidate audit A4: cancelling the exam is not the resolution of an urgent condition. An open alert on a
 * cancelled case stays in the queue, keeps its stage, events, times and responsibilities, and stays actionable by the
 * roles the institution policy allows. Resolving it never reopens the cancelled exam.
 */

beforeEach(fn () => seedDemo());

function rcUrgentStep(ImagingCase $case, string $slug, string $role, UrgentAlert $alert, string $step, array $data = [])
{
    $case->refresh();

    return test()->actingAs(demoUser($slug, $role))->post(route('urgent.step', [$case, $alert->id, $step]), $data + ['version' => $case->version]);
}

/** A case the radiologist declines (CANCELED) while the patient's urgent alert is still open. */
function rcCancelledWithAlert(string $slug): array
{
    $f = app(ScenarioFactory::class);
    $case = $f->nurseValidate(scenarioCase($slug, 'routine'), 0.9);
    if ($slug === 'demo-sp') {
        $case = $f->technologistEscalate($case); // the technologist raises a concern; the radiologist decides
    }
    $alert = app(UrgencyService::class)->raise($case->refresh(), demoUser($slug, 'patient'), 'patient_button');
    act(demoUser($slug, 'radiologist'), $case->refresh(), 'record_decision', ['decision' => 'decline', 'reason' => 'Exam not indicated (simulated).'])->assertSessionMissing('error');
    expect($case->refresh()->state)->toBe(CaseState::Canceled)->and($alert->refresh()->status)->toBe('OPEN');

    return [$case, $alert];
}

it('keeps an open alert on a cancelled case in the nurse queue and lets the nurse resolve it when the institution allows nursing to resolve; the exam stays cancelled', function () {
    allowNurseUrgentResolution('demo-sp'); // institutional option: nurse or radiologist resolves after assessment
    [$case, $alert] = rcCancelledWithAlert('demo-sp');
    $nurse = demoUser('demo-sp', 'nurse');

    $this->actingAs($nurse)->get(route('worklist'))->assertInertia(fn ($p) => $p->where('queue', fn ($q) => collect($q)->contains(fn ($r) => $r['id'] === $case->id && $r['nextAction'] === 'Handle the urgent alert' && $r['priority'] === 0)));
    $this->actingAs($nurse)->get(route('cases.show', $case))->assertInertia(fn ($p) => $p->where('urgent.active', true)->where('urgent.can.resolve', true)
        ->where('actions', fn ($a) => collect($a)->contains(fn ($x) => $x['name'] === 'resolve_urgent_alert')));

    rcUrgentStep($case, 'demo-sp', 'nurse', $alert, 'acknowledge')->assertSessionHas('success');
    rcUrgentStep($case, 'demo-sp', 'nurse', $alert, 'assess', ['assessment' => 'Called the patient back; seen in person (simulated).', 'action_taken' => 'Observed, vital signs normal (simulated).'])->assertSessionHas('success');
    act($nurse, $case->refresh(), 'resolve_urgent_alert', ['reason' => 'Assessed in person; no ongoing concern (simulated).'])->assertSessionMissing('error');

    $alert->refresh();
    expect($alert->status)->toBe('RESOLVED')->and($alert->resolver_role)->toBe('nurse')
        ->and($alert->events()->pluck('kind')->all())->toBe(['raised', 'acknowledged', 'assessment', 'resolved'])
        ->and($case->refresh()->state)->toBe(CaseState::Canceled) // never reopened
        ->and(app(UrgencyService::class)->isActive($case))->toBeFalse();
});

it('by default the nurse refers without getting stuck and the radiologist resolves the alert on the cancelled case', function () {
    [$case, $alert] = rcCancelledWithAlert('demo-us');
    $nurse = demoUser('demo-us', 'nurse');
    rcUrgentStep($case, 'demo-us', 'nurse', $alert, 'assess', ['assessment' => 'Seen in person (simulated).', 'action_taken' => 'Kept under observation (simulated).'])->assertSessionHas('success');
    act($nurse, $case->refresh(), 'resolve_urgent_alert', ['reason' => 'x'])->assertForbidden();
    rcUrgentStep($case, 'demo-us', 'nurse', $alert, 'refer', ['question' => 'Please review the urgent report (simulated).'])->assertSessionHas('success');

    $rad = demoUser('demo-us', 'radiologist');
    $this->actingAs($rad)->get(route('worklist'))->assertInertia(fn ($p) => $p->where('queue', fn ($q) => collect($q)->contains(fn ($r) => $r['id'] === $case->id && $r['nextAction'] === 'Physician review requested: urgent alert')));
    act($rad, $case->refresh(), 'resolve_urgent_alert', ['reason' => 'Reviewed; patient advised (simulated).'])->assertSessionMissing('error');
    expect($alert->refresh()->status)->toBe('RESOLVED')->and($alert->resolver_role)->toBe('radiologist')
        ->and($alert->events()->pluck('kind')->all())->toBe(['raised', 'assessment', 'referred', 'resolved'])
        ->and($case->refresh()->state)->toBe(CaseState::Canceled);
});

it('raising an alert and cancelling the case at the same time always leaves an actionable record (real processes)', function () {
    $db = raceDb();
    $ref = (new PDO('sqlite:'.$db))->query("select c.reference from imaging_cases c join institutions i on i.id = c.institution_id where i.slug = 'demo-sp' and c.scenario = 'routine' order by c.id limit 1")->fetchColumn();
    $prep = raceRun($db, [['prep_escalated', $ref]])[0];
    $results = raceRun($db, [['urgent_raise', $ref], ['case_decline', $ref.':'.$prep['version']]]);
    expect(array_column($results, 'result'))->not->toContain('error', json_encode($results));
    $pdo = new PDO('sqlite:'.$db);
    $caseId = (int) $pdo->query("select id from imaging_cases where reference = '$ref'")->fetchColumn();
    $openAlerts = (int) $pdo->query("select count(*) from urgent_alerts where imaging_case_id = $caseId and status = 'OPEN'")->fetchColumn();
    $openTasks = (int) $pdo->query("select count(*) from care_tasks where imaging_case_id = $caseId and status = 'OPEN'")->fetchColumn();
    // Whatever the order: the patient's report exists as an open alert (actionable on the case) or an open care task.
    expect($openAlerts + $openTasks)->toBeGreaterThanOrEqual(1, json_encode($results));
})->skip(fn () => ! is_file(base_path('.env')), 'needs the app key from .env for worker processes');
