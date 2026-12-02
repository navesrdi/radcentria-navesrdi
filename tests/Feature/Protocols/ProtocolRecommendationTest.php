<?php

use App\Models\ClinicianDecision;
use App\Models\Protocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * Marie's protocol recommendation: the model chooses only among the institution's approved candidates, its choice is
 * validated server-side, the result is cached per case version / safety facts (no repeat call), a fallback is labeled
 * as deterministic, and nothing is approved, assigned or decided.
 */

beforeEach(function () {
    seedDemo();
    Cache::flush();
    config(['radcentria.ai.api_key' => 'test-key']);
    $GLOBALS['prCalls'] = 0;
    $GLOBALS['prBodies'] = [];
    $GLOBALS['prInput'] = null;
    Http::fake(['api.anthropic.com/*' => function (Request $request) {
        $GLOBALS['prCalls']++;
        $GLOBALS['prBodies'][] = json_decode($request->body(), true);
        if ($GLOBALS['prInput'] === 'error') {
            return Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal']], 500);
        }

        return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'recommend_protocol', 'input' => $GLOBALS['prInput']]],
            'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 50, 'output_tokens' => 20]]);
    }]);
});

it('recommends one of the approved candidates with a rationale, and changes nothing', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Contrast-enhanced study fits the indication [allergy.prior_reaction].', 'factors' => ['Indication fits'], 'safety' => []];
    $before = [$case->version, $case->status->value ?? $case->status, $case->protocol_id, ClinicianDecision::count()];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($r['origin'])->toBe('ai')
        ->and($r['recommended']['code'])->toBe('CT-AP-IV')
        ->and($r['rationale'])->not->toContain('allergy.prior_reaction')
        ->and($r['caseVersion'])->toBe($case->version);
    // The model only saw candidate codes (strict enum) and nothing was decided or assigned.
    $enum = $GLOBALS['prBodies'][0]['tools'][0]['input_schema']['properties']['protocol_code']['enum'];
    expect($enum)->toContain('CT-AP-IV')->toContain('none')->not->toContain('CT-HEAD-NC');
    $case->refresh();
    expect([$case->version, $case->status->value ?? $case->status, $case->protocol_id, ClinicianDecision::count()])->toBe($before);
});

it('does not call the model again while nothing relevant changed', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Fits.', 'factors' => [], 'safety' => []];
    $this->actingAs(demoUser('demo-sp', 'radiologist'));

    $this->getJson(route('cases.protocol-recommendation', $case))->assertOk();
    $second = $this->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($GLOBALS['prCalls'])->toBe(1)->and($second['cached'])->toBeTrue();
    // A new case version (context change) re-evaluates.
    $case->increment('version');
    $this->getJson(route('cases.protocol-recommendation', $case))->assertOk();
    expect($GLOBALS['prCalls'])->toBe(2);
});

it('rejects a code outside the candidates and falls back to the labeled deterministic suggestion', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-HEAD-NC', 'rationale' => 'Invented choice.', 'factors' => [], 'safety' => []];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($r['origin'])->toBe('deterministic')
        ->and($r['rationale'])->not->toContain('Invented')
        ->and(Protocol::find($r['recommended']['id'])->institution_id)->toBe($case->institution_id);
});

it('labels the fallback when the model fails, and works without any API key', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $GLOBALS['prInput'] = 'error';
    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();
    expect($r['origin'])->toBe('deterministic')->and($r['recommended'])->not->toBeNull();

    Cache::flush();
    config(['radcentria.ai.api_key' => null]);
    $calls = $GLOBALS['prCalls'];
    $r = $this->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();
    expect($r['origin'])->toBe('deterministic')->and($GLOBALS['prCalls'])->toBe($calls);
});

it('never recommends a protocol that is not approved (DRAFT library entries)', function () {
    $case = scenarioCase('demo-sp', 'mri_example');
    $GLOBALS['prInput'] = ['protocol_code' => 'none', 'rationale' => 'No approved candidate.', 'factors' => [], 'safety' => []];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    if ($r['recommended']) {
        expect(Protocol::find($r['recommended']['id'])->status)->toBe('APPROVED');
    }
    foreach ($r['alternatives'] as $a) {
        expect($a['selectable'])->toBe($a['status'] === 'APPROVED');
    }
});

it('keeps deterministic blockers visible whatever the model says', function () {
    $case = scenarioCase('demo-sp', 'hero');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'All good, ready.', 'factors' => [], 'safety' => []];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($r['status'])->not->toBe('ready_for_review')->and($r['pending'])->not->toBeEmpty();
});

it('is limited to radiologists and technologists of the case institution', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $this->actingAs(demoUser('demo-sp', 'nurse'))->getJson(route('cases.protocol-recommendation', $case))->assertForbidden();
    $this->actingAs(demoUser('demo-us', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertForbidden();
    $this->actingAs(demoUser('demo-sp', 'technologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk();
});
