<?php

use App\Domain\Cases\FactService;
use App\Models\ImagingCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    seedDemo();
    config(['radcentria.siim.api_key' => 'siimrsna_test_key', 'radcentria.siim.fhir_base_url' => 'https://hackathon.siim.org/fhir/']);
});

function fhirBundle(array $resources): array
{
    return ['resourceType' => 'Bundle', 'type' => 'searchset', 'entry' => array_map(fn ($r) => ['resource' => $r], $resources)];
}

it('reads a live synthetic Patient + ImagingStudy and imports them with live provenance', function () {
    Http::fake([
        'hackathon.siim.org/fhir/Patient?*' => Http::response(fhirBundle([['resourceType' => 'Patient', 'id' => 'siimandy', 'name' => [['given' => ['Andy'], 'family' => 'SIIM']], 'gender' => 'male', 'birthDate' => '1965-04-01']])),
        'hackathon.siim.org/fhir/Patient/siimandy' => Http::response(['resourceType' => 'Patient', 'id' => 'siimandy', 'name' => [['given' => ['Andy'], 'family' => 'SIIM']], 'gender' => 'male', 'birthDate' => '1965-04-01']),
        'hackathon.siim.org/fhir/ImagingStudy*' => Http::response(fhirBundle([['resourceType' => 'ImagingStudy', 'id' => 'st1', 'started' => '2020-01-02T10:00:00Z', 'modality' => [['coding' => [['code' => 'CT']]]], 'description' => 'CT CHEST']])),
    ]);
    $nurse = demoUser('demo-sp', 'nurse');

    $this->actingAs($nurse)->get(route('fhir.index'))->assertInertia(fn ($p) => $p->where('mode', 'live')->where('patients.0.id', 'siimandy'));
    $this->actingAs($nurse)->post(route('fhir.import'), ['fhir_id' => 'siimandy'])->assertRedirect();

    $case = ImagingCase::where('scenario', 'fhir')->latest('id')->firstOrFail();
    $fact = app(FactService::class)->current($case)['prior_imaging'];
    expect($fact->source_type->value)->toBe('imported')->and($fact->source_detail)->toBe('SIIM FHIR (live)');
    expect($fact->value)->toContain('2020-01-02 · CT · CT CHEST');
    expect($case->patient->external_id)->toBe('siimandy')->and($case->state->value)->toBe('INTAKE_SUBMITTED');

    // Correct headers; key never in the URL.
    Http::assertSent(fn (Request $r) => $r->hasHeader('apikey', 'siimrsna_test_key') && $r->hasHeader('Accept', 'application/fhir+json') && ! str_contains($r->url(), 'siimrsna'));
    // Missing checklist items are not assumed negative.
    expect(app(\App\Domain\Screening\ScreeningEngine::class)->evaluate($case)['status']->value)->toBe('INFORMATION_REQUIRED');
});

/** H — SIIM unavailable or 429 -> offline state; demo still runs. */
it('falls back to labeled offline fixtures on 429 or outage (H)', function (int $status) {
    Http::fake(['hackathon.siim.org/*' => Http::response(['issue' => 'x'], $status, ['Retry-After' => '30'])]);
    $nurse = demoUser('demo-sp', 'nurse');

    $this->actingAs($nurse)->get(route('fhir.index'))->assertInertia(fn ($p) => $p->where('mode', 'offline')->where('patients.0.id', 'offline-fixture-1'));
    $this->actingAs($nurse)->post(route('fhir.import'), ['fhir_id' => 'offline-fixture-1'])->assertRedirect();

    $case = ImagingCase::where('scenario', 'fhir')->latest('id')->firstOrFail();
    $fact = app(FactService::class)->current($case)['prior_imaging'];
    expect($fact->source_detail)->toBe('SIIM FHIR offline fixture (not from server)');
})->with([429, 503, 403]);

it('works offline without a key and makes no network call', function () {
    config(['radcentria.siim.api_key' => null]);
    Http::preventStrayRequests();
    $this->actingAs(demoUser('demo-sp', 'nurse'))->get(route('fhir.index'))
        ->assertInertia(fn ($p) => $p->where('mode', 'offline')->where('reason', 'no SIIM_API_KEY configured'));
});

it('restricts FHIR import to nurses', function () {
    $this->actingAs(demoUser('demo-sp', 'technologist'))->get(route('fhir.index'))->assertForbidden();
    $this->actingAs(demoUser('demo-sp', 'patient'))->post(route('fhir.import'), ['fhir_id' => 'x'])->assertForbidden();
});

it('honours Retry-After across requests: no new call before the window ends', function () {
    Http::fake(['hackathon.siim.org/*' => Http::response([], 429, ['Retry-After' => '45'])]);
    $client = app(App\Domain\Fhir\SiimFhirClient::class);

    expect($client->get('Patient', ['name' => 'SIIM', '_count' => 10])['ok'])->toBeFalse();
    $second = $client->get('Patient', ['name' => 'SIIM', '_count' => 10]);
    expect($second['ok'])->toBeFalse()->and($second['reason'])->toContain('waiting until');
    Http::assertSentCount(1);

    $this->travel(46)->seconds();
    $client->get('Patient', ['name' => 'SIIM', '_count' => 10]);
    Http::assertSentCount(2);
});

it('waits a short Retry-After within the request and then retries once', function () {
    Http::fakeSequence('hackathon.siim.org/*')
        ->push([], 429, ['Retry-After' => '1'])
        ->push(fhirBundle([]), 200);
    $r = app(App\Domain\Fhir\SiimFhirClient::class)->get('Patient', ['name' => 'SIIM', '_count' => 10]);
    expect($r['ok'])->toBeTrue();
    Http::assertSentCount(2);
});

it('stops after a 403 instead of retrying in a loop, and mentions key expiry', function () {
    Http::fake(['hackathon.siim.org/*' => Http::response([], 403)]);
    $client = app(App\Domain\Fhir\SiimFhirClient::class);
    expect($client->get('Patient')['reason'])->toContain('Dec 2, 2026');
    $client->get('Patient');
    $client->get('ImagingStudy', ['patient' => 'x', '_count' => 5]);
    Http::assertSentCount(1);
});

it('backs off 30-60 s on 5xx', function () {
    Http::fake(['hackathon.siim.org/*' => Http::response([], 503)]);
    $client = app(App\Domain\Fhir\SiimFhirClient::class);
    $client->get('Patient');
    $client->get('Patient');
    Http::assertSentCount(1);
    $this->travel(61)->seconds();
    $client->get('Patient');
    Http::assertSentCount(2);
});

it('parses Retry-After as seconds or HTTP-date, and knows the daily reset window', function () {
    expect(App\Domain\Fhir\SiimFhirClient::retryAfterSeconds('12'))->toBe(12);
    expect(App\Domain\Fhir\SiimFhirClient::retryAfterSeconds(gmdate('D, d M Y H:i:s', time() + 20).' GMT'))->toBeBetween(18, 21);
    expect(App\Domain\Fhir\SiimFhirClient::retryAfterSeconds(null))->toBe(30);
    $reset = Carbon\CarbonImmutable::parse('2026-12-01 03:05:00', 'America/New_York');
    expect(App\Domain\Fhir\SiimFhirClient::inResetWindow($reset))->toBeTrue();
    expect(App\Domain\Fhir\SiimFhirClient::inResetWindow($reset->addMinutes(20)))->toBeFalse();
});
