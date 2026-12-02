<?php

use App\Domain\Protocols\ProtocolRecommender;
use App\Models\ClinicianDecision;
use App\Models\ImagingCase;
use App\Models\Protocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * Marie's protocol recommendation: the model chooses only among the institution's approved candidates, its choice is
 * validated server-side, the result is cached per case version / safety facts (no repeat call), a fallback is labeled
 * as deterministic, and nothing is approved, assigned or decided.
 */

/** A demo case moved to a state where the recommendation is pertinent (seeded cases start before protocol review). */
function prCase(string $scenario, string $state = 'PROTOCOL_REVIEW'): ImagingCase
{
    $case = scenarioCase('demo-sp', $scenario);
    ImagingCase::whereKey($case->id)->update(['state' => $state]);

    return $case->refresh();
}

function prGet(ImagingCase $case, array $query = []): array
{
    return test()->getJson(route('cases.protocol-recommendation', ['case' => $case->id] + $query))->assertOk()->json();
}

beforeEach(function () {
    ProtocolRecommender::$lockWait = 5;
    seedDemo();
    Cache::flush();
    config(['radcentria.ai.api_key' => 'test-key']);
    $GLOBALS['prCalls'] = 0;
    $GLOBALS['prBodies'] = [];
    $GLOBALS['prInput'] = null;
    $GLOBALS['prHook'] = null;
    Http::fake(['api.anthropic.com/*' => function (Request $request) {
        $GLOBALS['prCalls']++;
        $GLOBALS['prBodies'][] = json_decode($request->body(), true);
        if ($GLOBALS['prHook']) {
            ($GLOBALS['prHook'])();
        }
        if ($GLOBALS['prInput'] === 'error') {
            return Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal']], 500);
        }

        return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'recommend_protocol', 'input' => $GLOBALS['prInput']]],
            'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 50, 'output_tokens' => 20]]);
    }]);
});

it('recommends one of the approved candidates with a rationale, and changes nothing', function () {
    $case = prCase('routine');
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
    $case = prCase('routine');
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
    $case = prCase('routine');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-HEAD-NC', 'rationale' => 'Invented choice.', 'factors' => [], 'safety' => []];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($r['origin'])->toBe('deterministic')
        ->and($r['rationale'])->not->toContain('Invented')
        ->and(Protocol::find($r['recommended']['id'])->institution_id)->toBe($case->institution_id);
});

it('labels the fallback when the model fails, and works without any API key', function () {
    $case = prCase('routine');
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
    $case = prCase('mri_example');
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
    $case = prCase('hero');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'All good, ready.', 'factors' => [], 'safety' => []];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($r['status'])->not->toBe('ready_for_review')->and($r['pending'])->not->toBeEmpty();
});

it('is limited to radiologists and technologists of the case institution', function () {
    $case = prCase('routine');
    $this->actingAs(demoUser('demo-sp', 'nurse'))->getJson(route('cases.protocol-recommendation', $case))->assertForbidden();
    $this->actingAs(demoUser('demo-us', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertForbidden();
    $this->actingAs(demoUser('demo-sp', 'technologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk();
});

it('offers the model only fully compatible approved protocols; incompatible ones are separate modification options', function () {
    $case = prCase('routine'); // CT abdomen/pelvis, iodinated contrast requested
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Contrast-enhanced study fits the indication.', 'factors' => [], 'safety' => []];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    $enum = $GLOBALS['prBodies'][0]['tools'][0]['input_schema']['properties']['protocol_code']['enum'];
    expect($enum)->toBe(['CT-AP-IV', 'none'])
        ->and($r['recommended']['code'])->toBe('CT-AP-IV')
        ->and($r['recommended']['fit'])->toBe('match')
        ->and(array_column($r['modificationOptions'], 'code'))->toBe(['CT-AP-NC'])
        ->and(array_column($r['alternatives'], 'code'))->not->toContain('CT-AP-NC');
    // The non-compatible protocol is not even described to the model.
    expect(json_encode($GLOBALS['prBodies'][0]['messages']))->not->toContain('CT-AP-NC');
});

it('abstains clearly without any model call when no compatible approved protocol exists', function () {
    $case = prCase('routine');
    Protocol::where('institution_id', $case->institution_id)->where('code', 'CT-AP-IV')->update(['status' => 'DRAFT']);

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($GLOBALS['prCalls'])->toBe(0)
        ->and($r['recommended'])->toBeNull()
        ->and($r['status'])->toBeIn(['no_match', 'needs_info'])
        ->and($r['origin'])->toBe('deterministic')
        ->and($r['rationale'])->toContain('No approved protocol matches the request')
        ->and(array_column($r['modificationOptions'], 'code'))->toBe(['CT-AP-NC']);
});

it('replaces a rationale that contradicts the ordered contrast with the deterministic one', function () {
    $case = prCase('routine');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'A study without contrast is sufficient here.', 'factors' => [], 'safety' => []];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($GLOBALS['prCalls'])->toBe(1)
        ->and($r['origin'])->toBe('deterministic')
        ->and($r['rationale'])->not->toContain('without contrast')
        ->and($r['rationale'])->toContain('Matches the requested exam');
});

it('replaces a rationale claiming nothing is open while deterministic open points exist', function () {
    $case = prCase('hero');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Contrast-enhanced study; no open issues.', 'factors' => [], 'safety' => []];

    $r = $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('cases.protocol-recommendation', $case))->assertOk()->json();

    expect($r['pending'])->not->toBeEmpty()
        ->and($r['origin'])->toBe('deterministic')
        ->and($r['rationale'])->not->toContain('no open issues');
});

it('keyword checks: contrast and open-point contradictions', function () {
    expect(ProtocolRecommender::contradictsContrast('Non-contrast CT is enough.', 'iodinated'))->toBeTrue()
        ->and(ProtocolRecommender::contradictsContrast('Gadolinium-enhanced study.', 'iodinated'))->toBeTrue()
        ->and(ProtocolRecommender::contradictsContrast('Contrast-enhanced CT; no contrast allergy reported.', 'iodinated'))->toBeFalse()
        ->and(ProtocolRecommender::contradictsContrast('Exame com contraste iodado.', 'none'))->toBeTrue()
        ->and(ProtocolRecommender::contradictsContrast('Exame sem contraste.', 'none'))->toBeFalse()
        ->and(ProtocolRecommender::claimsNothingPending('Ready for acquisition.'))->toBeTrue()
        ->and(ProtocolRecommender::claimsNothingPending('Review the eGFR before contrast.'))->toBeFalse();
});

it('caches a fallback only briefly and refresh=1 calls the model again after a failure', function () {
    $case = prCase('routine');
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    $GLOBALS['prInput'] = 'error';
    expect(prGet($case)['origin'])->toBe('deterministic');
    expect(prGet($case)['cached'])->toBeTrue();
    expect($GLOBALS['prCalls'])->toBe(1);

    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Contrast-enhanced study fits the indication.', 'factors' => [], 'safety' => []];
    $r = prGet($case, ['refresh' => 1]);
    expect($GLOBALS['prCalls'])->toBe(2)->and($r['origin'])->toBe('ai');

    // Repeated refreshes do not re-generate an AI result more than once per minute per key.
    prGet($case, ['refresh' => 1]);
    prGet($case, ['refresh' => 1]);
    expect($GLOBALS['prCalls'])->toBe(2);

    // Without refresh, the fallback simply expires after ~2 minutes.
    Cache::flush();
    $GLOBALS['prInput'] = 'error';
    prGet($case);
    $this->travel(3)->minutes();
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Contrast-enhanced study.', 'factors' => [], 'safety' => []];
    expect(prGet($case)['origin'])->toBe('ai');
});

it('re-evaluates when the institution catalog changes', function () {
    $case = prCase('routine');
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Contrast-enhanced study.', 'factors' => [], 'safety' => []];
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    prGet($case);
    prGet($case);
    expect($GLOBALS['prCalls'])->toBe(1);

    $this->travel(5)->seconds();
    Protocol::where('institution_id', $case->institution_id)->where('code', 'CT-AP-IV')->first()->update(['name' => 'CT abdomen/pelvis with IV contrast (rev. 2)']);
    $r = prGet($case);
    expect($GLOBALS['prCalls'])->toBe(2)->and($r['recommended']['name'])->toContain('rev. 2');
});

it('is not applicable outside protocol review states and never calls the model there', function () {
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Contrast-enhanced study.', 'factors' => [], 'safety' => []];
    foreach (['INTAKE_SUBMITTED', 'PROTOCOL_ASSIGNED', 'READY_FOR_ACQUISITION', 'COMPLETE'] as $state) {
        expect(prGet(prCase('routine', $state))['status'])->toBe('not_applicable');
    }
    expect($GLOBALS['prCalls'])->toBe(0);
    foreach (['ESCALATED', 'HOLD', 'INFORMATION_REQUIRED'] as $state) {
        expect(prGet(prCase('routine', $state))['status'])->not->toBe('not_applicable');
    }
});

it('runs one generation per key: a concurrent request answers rule-based without a second model call', function () {
    $case = prCase('routine');
    $user = demoUser('demo-sp', 'radiologist');
    ProtocolRecommender::$lockWait = 0;
    $GLOBALS['prInput'] = ['protocol_code' => 'CT-AP-IV', 'rationale' => 'Contrast-enhanced study.', 'factors' => [], 'safety' => []];
    $GLOBALS['prNested'] = null;
    // While the first generation is in flight (inside the model call), a second request for the same key arrives.
    $GLOBALS['prHook'] = function () use ($case, $user) {
        $GLOBALS['prNested'] ??= app(ProtocolRecommender::class)->for($case->fresh(), $user);
    };

    $this->actingAs($user);
    $first = prGet($case);
    $second = prGet($case);

    expect($GLOBALS['prCalls'])->toBe(1)
        ->and($GLOBALS['prNested']['origin'])->toBe('deterministic')
        ->and($GLOBALS['prNested']['busy'])->toBeTrue()
        ->and($first['origin'])->toBe('ai')
        ->and($second['cached'])->toBeTrue();
});
