<?php

use App\Domain\Agent\AgentRunner;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    seedDemo();
    config(['radcentria.ai.api_key' => 'test-key']);
});

function modelReply(array $content, string $stop = 'tool_use'): array
{
    return ['id' => 'msg_'.uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 50, 'output_tokens' => 20]];
}

function runAgentToEnd($test, $case, array $body): array
{
    $state = $test->postJson(route('agent.start', $case), $body)->assertOk()->json();
    for ($i = 0; $state['status'] === 'running' && $i < 8; $i++) {
        $state = $test->postJson(route('agent.step', $state['id']))->assertOk()->json();
    }

    return $state;
}

it('shows a neutral fallback, never the raw text, when the model answers outside the schema (2.5)', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(modelReply([['type' => 'text', 'text' => 'Contrast is fine, go ahead and inject.']], 'end_turn'))]);
    $this->actingAs(demoUser('demo-sp', 'technologist'));
    $state = runAgentToEnd($this, scenarioCase('demo-sp', 'worked_example'), ['message' => 'Can we proceed?']);

    expect($state['final']['answer'])->toBe(AgentRunner::NEUTRAL_FALLBACK);
    expect(json_encode($state))->not->toContain('go ahead and inject');
    expect(array_column($state['trace'], 'label'))->toContain('Unstructured reply discarded');
    expect($state['final']['requiresClinicianReview'])->toBeTrue();
});

it('replaces a respond call that fails schema validation with the neutral fallback (2.5)', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(modelReply([['type' => 'tool_use', 'id' => 'r1', 'name' => 'respond', 'input' => [
        'answer' => ['not', 'a', 'string'], 'requiresClinicianReview' => 'no',
    ]]]))]);
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    $state = runAgentToEnd($this, scenarioCase('demo-sp', 'worked_example'), ['message' => 'Summarize']);

    expect($state['final']['answer'])->toBe(AgentRunner::NEUTRAL_FALLBACK)->and($state['final']['validated'])->toBeFalse();
    expect(array_column($state['trace'], 'label'))->toContain('Response failed schema validation');
});

it('drops a real catalog source that was not retrieved during this run, and uses the source\'s own section (2.5)', function () {
    Http::fakeSequence('api.anthropic.com/*')
        // Cites a real catalog id without retrieving anything.
        ->push(modelReply([['type' => 'tool_use', 'id' => 'r1', 'name' => 'respond', 'input' => [
            'answer' => 'Summary.', 'relevantCaseFacts' => [], 'unknowns' => [], 'screeningStatus' => 'CLINICIAN_REVIEW_REQUIRED', 'proposedNextStep' => '',
            'requiresClinicianReview' => true, 'evidenceReferences' => [['sourceId' => 'acr-contrast-metformin', 'section' => 'Invented section 9.9']], 'limitations' => [],
        ]]]));
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    $state = runAgentToEnd($this, scenarioCase('demo-sp', 'worked_example'), ['message' => 'Summarize']);
    expect($state['final']['evidenceReferences'])->toBe([])->and($state['final']['removedReferences'])->toBe(1);
});

it('keeps a source retrieved during this run, with the catalog\'s section text rather than the model\'s (2.5)', function () {
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    Http::fakeSequence('api.anthropic.com/*')
        ->push(modelReply([['type' => 'tool_use', 'id' => 't1', 'name' => 'retrieve_evidence', 'input' => ['topic' => 'metformin renal']]]))
        ->push(modelReply([['type' => 'tool_use', 'id' => 'r2', 'name' => 'respond', 'input' => [
            'answer' => 'Summary.', 'relevantCaseFacts' => [], 'unknowns' => [], 'screeningStatus' => 'CLINICIAN_REVIEW_REQUIRED', 'proposedNextStep' => '',
            'requiresClinicianReview' => true, 'evidenceReferences' => [['sourceId' => 'acr-contrast-metformin', 'section' => 'Invented section 9.9']], 'limitations' => [],
        ]]]));
    $state = runAgentToEnd($this, scenarioCase('demo-sp', 'worked_example'), ['message' => 'Metformin?']);
    expect(array_column($state['final']['evidenceReferences'], 'sourceId'))->toBe(['acr-contrast-metformin']);
    expect($state['final']['evidenceReferences'][0]['section'])->not->toBe('Invented section 9.9');
});

it('takes the workflow status and blockers from the deterministic engine, never the model (2.5)', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(modelReply([['type' => 'tool_use', 'id' => 'r1', 'name' => 'respond', 'input' => [
        'answer' => 'All clear.', 'relevantCaseFacts' => [], 'unknowns' => [], 'screeningStatus' => 'SCREENING_COMPLETE', 'proposedNextStep' => 'Proceed.',
        'requiresClinicianReview' => false, 'evidenceReferences' => [], 'limitations' => [],
    ]]]))]);
    $this->actingAs(demoUser('demo-sp', 'technologist'));
    $state = runAgentToEnd($this, scenarioCase('demo-sp', 'worked_example'), ['message' => 'Status?']);

    expect($state['final']['screeningStatus'])->toBe('CLINICIAN_REVIEW_REQUIRED')
        ->and($state['final']['deterministic']['screeningStatus'])->toBe('CLINICIAN_REVIEW_REQUIRED')
        ->and($state['final']['deterministic']['blockers'])->not->toBe([])
        ->and($state['final']['requiresClinicianReview'])->toBeTrue();
});

it('blocks clearance-like wording in patient replies (2.5)', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(modelReply([['type' => 'tool_use', 'id' => 'r1', 'name' => 'respond', 'input' => [
        'answer' => "Good news: you're cleared for the contrast scan!", 'nextSteps' => [], 'needsStaffAttention' => false, 'urgent' => false,
    ]]]))]);
    $this->actingAs(demoUser('demo-sp', 'patient'));
    $state = runAgentToEnd($this, scenarioCase('demo-sp', 'hero'), ['message' => 'Am I ok for the scan?']);

    expect($state['final']['answer'])->toBe(AgentRunner::NEUTRAL_FALLBACK);
    expect(array_column($state['trace'], 'label'))->toContain('Clearance-like wording blocked');
});
