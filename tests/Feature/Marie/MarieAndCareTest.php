<?php

use App\Domain\Cases\CasePresenter;
use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\CaseState;
use App\Models\FollowupItem;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => seedDemo());

function marieReply(array $content, string $stop = 'tool_use'): array
{
    return ['id' => 'msg_'.uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]];
}

function marieRun($test, $case, array $body): array
{
    $state = $test->postJson(route('agent.start', $case), $body)->assertOk()->json();
    for ($i = 0; $state['status'] === 'running' && $i < 8; $i++) {
        $state = $test->postJson(route('agent.step', $state['id']))->assertOk()->json();
    }

    return $state;
}

function stages(App\Models\ImagingCase $case, bool $patient = false): array
{
    return collect(app(CasePresenter::class)->careTimeline($case->refresh(), $patient)['stages'])->pluck('status', 'key')->all();
}

it('labels a live answer as live AI with its model, and never exposes prompts or keys', function () {
    config(['radcentria.ai.api_key' => 'test-key']);
    Http::fake(['api.anthropic.com/*' => Http::response(marieReply([['type' => 'tool_use', 'id' => 'r1', 'name' => 'respond', 'input' => [
        'answer' => 'Summary for review.', 'relevantCaseFacts' => [], 'unknowns' => [], 'screeningStatus' => 'NOT_EVALUATED', 'proposedNextStep' => '',
        'requiresClinicianReview' => true, 'evidenceReferences' => [], 'limitations' => [],
    ]]]))]);
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    $state = marieRun($this, scenarioCase('demo-sp', 'worked_example'), ['message' => 'Summarize']);

    expect($state['final']['meta'])->toMatchArray(['kind' => 'live_ai', 'validated' => true, 'model' => config('radcentria.ai.model')])
        ->and($state['final']['meta']['runId'])->toBe($state['id']);
    $json = json_encode($state);
    expect($json)->not->toContain('test-key')->not->toContain('You are Marie');
});

it('labels an unstructured live reply as a fallback, not as AI advice', function () {
    config(['radcentria.ai.api_key' => 'test-key']);
    Http::fake(['api.anthropic.com/*' => Http::response(marieReply([['type' => 'text', 'text' => 'Go ahead.']], 'end_turn'))]);
    $this->actingAs(demoUser('demo-sp', 'technologist'));
    $state = marieRun($this, scenarioCase('demo-sp', 'worked_example'), ['message' => 'Proceed?']);
    expect($state['final']['meta']['kind'])->toBe('fallback')->and($state['final']['meta']['model'])->toBeNull();
});

it('labels the scripted offline mode as not live AI, with the payload stored on the chat message', function () {
    config(['radcentria.ai.api_key' => null]);
    $case = scenarioCase('demo-sp', 'worked_example');
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    $state = marieRun($this, $case, ['message' => 'Summarize']);
    expect($state['final']['meta']['kind'])->toBe('offline_scripted');
    $msg = $case->messages()->where('author', 'agent')->latest('id')->first();
    expect($msg->payload['meta']['kind'])->toBe('offline_scripted')
        // The deterministic status still comes from the rules engine, not from Marie.
        ->and($msg->payload['deterministic']['screeningStatus'])->toBe($msg->payload['screeningStatus']);
});

it('derives the care timeline from recorded state only', function () {
    $hero = scenarioCase('demo-sp', 'hero');
    expect(stages($hero))->toBe(['preparation' => 'current', 'screening' => 'upcoming', 'protocol' => 'upcoming', 'acquisition' => 'upcoming', 'report' => 'upcoming', 'followup' => 'upcoming']);

    $routine = scenarioCase('demo-sp', 'routine'); // submitted, awaiting nursing
    expect(stages($routine))->toMatchArray(['preparation' => 'done', 'screening' => 'current', 'protocol' => 'upcoming']);

    // On hold: the protocol stage is blocked, never "done".
    $routine->forceFill(['state' => CaseState::Hold])->save();
    expect(stages($routine))->toMatchArray(['screening' => 'done', 'protocol' => 'blocked', 'acquisition' => 'upcoming']);

    // An open urgent alert blocks whatever stage is current.
    $routine->forceFill(['state' => CaseState::NursingReview])->save();
    app(UrgencyService::class)->raise($routine, demoUser('demo-sp', 'patient'), 'patient_button');
    $care = app(CasePresenter::class)->careTimeline($routine->refresh());
    expect($care['urgent'])->toBeTrue()->and(collect($care['stages'])->firstWhere('key', 'screening')['status'])->toBe('blocked');
});

it('marks report and follow-up done only when a signed report and a resolved item exist', function () {
    $case = scenarioCase('demo-sp', 'aftersign_example'); // complete, signed report, drafted items
    $s = stages($case);
    expect($s['acquisition'])->toBe('done')->and($s['report'])->toBe('done')->and($s['followup'])->toBe('current');

    FollowupItem::where('imaging_case_id', $case->id)->update(['status' => 'REJECTED']);
    // Sprint 5: every proposal rejected → follow-up is explicitly "not applicable", never pending forever.
    expect(stages($case)['followup'])->toBe('not_applicable');

    FollowupItem::where('imaging_case_id', $case->id)->limit(1)->update(['status' => 'RESOLVED']);
    expect(stages($case)['followup'])->toBe('done');
});

it('shows patients "your care team" instead of internal role names', function () {
    $care = app(CasePresenter::class)->careTimeline(scenarioCase('demo-sp', 'routine'), true);
    $current = collect($care['stages'])->firstWhere('status', 'current');
    expect($current['owner'])->toBe('Your care team');
});
