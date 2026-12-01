<?php

use App\Domain\Cases\FactService;
use App\Domain\Fhir\FhirImporter;
use App\Domain\Fhir\SiimFhirClient;
use App\Domain\Screening\ScreeningEngine;
use App\Models\ImagingCase;
use Carbon\CarbonImmutable;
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
        'hackathon.siim.org/fhir/ImagingStudy*' => Http::response(fhirBundle([['resourceType' => 'ImagingStudy', 'id' => 'st1', 'subject' => ['reference' => 'Patient/siimandy'], 'started' => '2020-01-02T10:00:00Z', 'modality' => [['coding' => [['code' => 'CT']]]], 'description' => 'CT CHEST']])),
    ]);
    $nurse = demoUser('demo-sp', 'nurse');

    $this->actingAs($nurse)->get(route('fhir.index'))->assertInertia(fn ($p) => $p->where('mode', 'live')->where('patients.0.id', 'siimandy'));
    $this->actingAs($nurse)->post(route('fhir.import'), ['fhir_id' => 'siimandy'])->assertRedirect();

    $case = ImagingCase::where('scenario', 'fhir')->latest('id')->firstOrFail();
    $fact = app(FactService::class)->current($case)['prior_imaging'];
    expect($fact->source_type->value)->toBe('imported')->and($fact->source_detail)->toBe('SIIM FHIR (live)');
    expect($fact->value)->toContain('2020-01-02 · CT · CT CHEST');
    expect($case->patient->external_id)->toBe('siimandy')->and($case->state->value)->toBe('INTAKE_SUBMITTED');
    // Administrative gender is kept, but not used as clinical sex.
    expect($case->patient->administrative_gender)->toBe('male')->and($case->patient->sex)->toBe('U');

    // Correct headers; key never in the URL.
    Http::assertSent(fn (Request $r) => $r->hasHeader('apikey', 'siimrsna_test_key') && $r->hasHeader('Accept', 'application/fhir+json') && ! str_contains($r->url(), 'siimrsna'));
    // Missing checklist items are not assumed negative.
    expect(app(ScreeningEngine::class)->evaluate($case)['status']->value)->toBe('INFORMATION_REQUIRED');
});

/** H — SIIM unavailable or 429 -> offline state; fixtures stay a separate, labeled choice; demo still runs. */
it('lists labeled fixtures separately on 429 or outage and imports one only when explicitly chosen (H)', function (int $status) {
    Http::fake(['hackathon.siim.org/*' => Http::response(['issue' => 'x'], $status, ['Retry-After' => '30'])]);
    $nurse = demoUser('demo-sp', 'nurse');

    $this->actingAs($nurse)->get(route('fhir.index'))->assertInertia(fn ($p) => $p->where('mode', 'offline')->where('liveStatus', 'failed')
        ->has('patients', 0)->where('fixtures.0.id', 'offline-fixture-1'));
    $this->actingAs($nurse)->post(route('fhir.import'), ['fhir_id' => 'offline-fixture-1', 'source' => 'fixture'])->assertRedirect();

    $case = ImagingCase::where('scenario', 'fhir')->latest('id')->firstOrFail();
    $fact = app(FactService::class)->current($case)['prior_imaging'];
    expect($fact->source_detail)->toBe('SIIM FHIR offline fixture (not from server)');
})->with([429, 503, 403]);

it('never substitutes a fixture when the live Patient read fails (2.7)', function () {
    Http::fake(['hackathon.siim.org/*' => Http::response(['issue' => 'x'], 404)]);
    $before = ImagingCase::count();
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('fhir.import'), ['fhir_id' => 'siimandy', 'source' => 'live'])
        ->assertSessionHas('error', fn ($e) => str_contains($e, 'Nothing was imported'));
    expect(ImagingCase::count())->toBe($before);
});

it('rejects a live response whose id or type does not match the request (2.7)', function () {
    Http::fake(['hackathon.siim.org/fhir/Patient/siimandy' => Http::response(['resourceType' => 'Patient', 'id' => 'someone-else', 'birthDate' => '1970-01-01'])]);
    $before = ImagingCase::count();
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('fhir.import'), ['fhir_id' => 'siimandy'])->assertSessionHas('error');
    expect(ImagingCase::count())->toBe($before);
});

it('refuses mixing sources: a fixture id cannot be imported as live and vice versa (2.7)', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->post(route('fhir.import'), ['fhir_id' => 'offline-fixture-1', 'source' => 'live'])->assertSessionHas('error');
    $this->actingAs($nurse)->post(route('fhir.import'), ['fhir_id' => 'siimandy', 'source' => 'fixture'])->assertSessionHas('error');
});

it('distinguishes failed, empty and partial ImagingStudy results and never labels them verified (2.7)', function (string $kind, $response, string $detail, string $valuePart) {
    Http::fake([
        'hackathon.siim.org/fhir/Patient/p1' => Http::response(['resourceType' => 'Patient', 'id' => 'p1', 'name' => [['text' => 'P One']], 'gender' => 'female', 'birthDate' => '1970-05-05']),
        'hackathon.siim.org/fhir/ImagingStudy*' => $response,
    ]);
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('fhir.import'), ['fhir_id' => 'p1'])->assertRedirect();
    $fact = app(FactService::class)->current(ImagingCase::where('scenario', 'fhir')->latest('id')->firstOrFail())['prior_imaging'];
    expect($fact->source_detail)->toBe($detail)->and($fact->value)->toContain($valuePart)->and($fact->note)->toContain("ImagingStudy: {$kind}");
})->with([
    'failed' => ['failed', fn () => Http::response([], 500), 'SIIM FHIR (live) — ImagingStudy read failed', 'prior imaging unknown'],
    'empty' => ['empty', fn () => Http::response(fhirBundle([])), 'SIIM FHIR (live)', 'No ImagingStudy resources returned'],
    'partial (wrong subject excluded)' => ['partial', fn () => Http::response(fhirBundle([
        ['resourceType' => 'ImagingStudy', 'id' => 'ok1', 'subject' => ['reference' => 'Patient/p1'], 'started' => '2021-03-03', 'description' => 'CT ABD'],
        ['resourceType' => 'ImagingStudy', 'id' => 'bad', 'subject' => ['reference' => 'Patient/other'], 'description' => 'NOT MINE'],
    ])), 'SIIM FHIR (live, partial)', '1 resource(s) excluded'],
    'partial (more pages)' => ['partial', fn () => Http::response(fhirBundle([['resourceType' => 'ImagingStudy', 'id' => 'ok1', 'subject' => ['reference' => 'Patient/p1']]]) + ['link' => [['relation' => 'next', 'url' => 'x']]]), 'SIIM FHIR (live, partial)', 'more results exist'],
]);

it('keeps a year-only birth date as a year and computes age as a range (2.7)', function () {
    config(['radcentria.siim.api_key' => null]);
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('fhir.import'), ['fhir_id' => 'offline-fixture-3', 'source' => 'fixture'])->assertRedirect();
    $patient = ImagingCase::where('scenario', 'fhir')->latest('id')->firstOrFail()->patient;

    expect($patient->birth_date_precision)->toBe('year')->and($patient->birth_date_raw)->toBe('1960')->and($patient->birthDateLabel())->toBe('1960');
    [$min, $max] = $patient->ageBounds();
    expect($max - $min)->toBe(1);
    // eGFR needs an exact age and clinical sex: not computed, never guessed.
    $screen = app(ScreeningEngine::class)->evaluate(ImagingCase::where('scenario', 'fhir')->latest('id')->first());
    expect($screen['egfr']['status'])->toBe('not_applicable');
});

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
    $client = app(SiimFhirClient::class);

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
    $r = app(SiimFhirClient::class)->get('Patient', ['name' => 'SIIM', '_count' => 10]);
    expect($r['ok'])->toBeTrue();
    Http::assertSentCount(2);
});

it('stops after a 403 instead of retrying in a loop, and mentions key expiry', function () {
    Http::fake(['hackathon.siim.org/*' => Http::response([], 403)]);
    $client = app(SiimFhirClient::class);
    expect($client->get('Patient')['reason'])->toContain('Dec 2, 2026');
    $client->get('Patient');
    $client->get('ImagingStudy', ['patient' => 'x', '_count' => 5]);
    Http::assertSentCount(1);
});

it('backs off 30-60 s on 5xx', function () {
    Http::fake(['hackathon.siim.org/*' => Http::response([], 503)]);
    $client = app(SiimFhirClient::class);
    $client->get('Patient');
    $client->get('Patient');
    Http::assertSentCount(1);
    $this->travel(61)->seconds();
    $client->get('Patient');
    Http::assertSentCount(2);
});

it('parses Retry-After as seconds or HTTP-date, and knows the daily reset window', function () {
    expect(SiimFhirClient::retryAfterSeconds('12'))->toBe(12);
    expect(SiimFhirClient::retryAfterSeconds(gmdate('D, d M Y H:i:s', time() + 20).' GMT'))->toBeBetween(18, 21);
    expect(SiimFhirClient::retryAfterSeconds(null))->toBe(30);
    $reset = CarbonImmutable::parse('2026-12-01 03:05:00', 'America/New_York');
    expect(SiimFhirClient::inResetWindow($reset))->toBeTrue();
    expect(SiimFhirClient::inResetWindow($reset->addMinutes(20)))->toBeFalse();
});

it('reads the modality from the series when an R5 ImagingStudy has none at study level (found in the live test)', function () {
    $study = ['resourceType' => 'ImagingStudy', 'id' => 's1', 'started' => '2000-02-11', 'description' => 'CT TUMOR',
        'series' => [['modality' => ['coding' => [['code' => 'CT']]]], ['modality' => ['coding' => [['code' => 'PT']]]], ['modality' => ['code' => 'CT']]]];
    expect(FhirImporter::summarizeStudy($study))->toContain('CT/PT');
    expect(FhirImporter::summarizeStudy(['resourceType' => 'ImagingStudy', 'id' => 's2']))->toContain('modality not stated');
    // R4 Coding at study level still works.
    expect(FhirImporter::summarizeStudy(['resourceType' => 'ImagingStudy', 'id' => 's3', 'modality' => [['code' => 'MR']]]))->toContain('MR');
});

it('treats an OperationOutcome or a non-Bundle 200 as a failure, never as an empty confirmed result', function () {
    config(['radcentria.siim.api_key' => 'siimrsna_test']);
    Http::fake(['hackathon.siim.org/*' => Http::response(['resourceType' => 'OperationOutcome', 'issue' => [['severity' => 'error', 'code' => 'processing', 'diagnostics' => 'x']]], 200)]);
    $r = app(FhirImporter::class)->listPatients();
    expect($r['liveStatus'])->toBe('failed')->and($r['reason'])->toContain('OperationOutcome')->and($r['patients'])->toBe([]);
    expect(FhirImporter::classifyStudies(['resourceType' => 'Patient'], 'p1')['status'])->toBe('failed');
    expect(FhirImporter::classifyStudies(['resourceType' => 'Bundle', 'type' => 'searchset', 'entry' => []], 'p1')['status'])->toBe('empty');
});
