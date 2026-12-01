<?php

namespace App\Domain\Fhir;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowException;
use App\Models\ImagingCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reads one synthetic Patient plus linked ImagingStudy resources and imports them as a new case.
 *
 * Integrity rules:
 * - Live and fixture imports are separate, explicit choices. A failed live read imports NOTHING; it never
 *   substitutes a fixture patient. Fixture content is always labeled "offline fixture (not from server)".
 * - resourceType, resource id and ImagingStudy.subject are validated; mismatching studies are excluded.
 * - ImagingStudy results are classified: retrieved, partial, empty, or failed (never shown as verified when incomplete).
 * - Partial birth dates (YYYY / YYYY-MM) keep their precision; administrative gender is kept apart from the
 *   clinical sex used by equations (staff confirm clinical sex separately).
 */
class FhirImporter
{
    public const FIXTURE_PREFIX = 'offline-fixture-';

    public function __construct(private readonly SiimFhirClient $client, private readonly ScenarioFactory $factory, private readonly FactService $facts) {}

    /**
     * @return array{mode: 'live'|'offline', liveStatus: string, reason: ?string, patients: list<array>, fixtures: list<array>}
     */
    public function listPatients(): array
    {
        $fixtures = array_map(fn ($p) => self::summarizePatient($p) + ['source' => 'fixture'], self::fixtures()['patients']);
        if (! $this->client->configured()) {
            return ['mode' => 'offline', 'liveStatus' => 'unavailable', 'reason' => 'no SIIM_API_KEY configured', 'patients' => [], 'fixtures' => $fixtures];
        }
        $r = $this->client->get('Patient', ['name' => 'SIIM', '_count' => 10]);
        if (! $r['ok']) {
            return ['mode' => 'offline', 'liveStatus' => 'failed', 'reason' => $r['reason'], 'patients' => [], 'fixtures' => $fixtures];
        }
        // A 200 that is not a searchset Bundle (e.g. an OperationOutcome) is a failure, never "no patients".
        if ($why = self::unexpectedBundle($r['body'] ?? null)) {
            return ['mode' => 'offline', 'liveStatus' => 'failed', 'reason' => $why, 'patients' => [], 'fixtures' => $fixtures];
        }
        $patients = collect($r['body']['entry'] ?? [])
            ->map(fn ($e) => $e['resource'] ?? null)
            ->filter(fn ($p) => is_array($p) && ($p['resourceType'] ?? null) === 'Patient' && is_string($p['id'] ?? null) && ! str_starts_with($p['id'], self::FIXTURE_PREFIX))
            ->map(fn ($p) => self::summarizePatient($p) + ['source' => 'live'])
            ->values()->all();

        return ['mode' => 'live', 'liveStatus' => $patients ? 'retrieved' : 'empty', 'reason' => null, 'patients' => $patients, 'fixtures' => $fixtures];
    }

    public function import(string $fhirId, User $actor, ?string $source = null): ImagingCase
    {
        $isFixture = str_starts_with($fhirId, self::FIXTURE_PREFIX);
        $source ??= $isFixture ? 'fixture' : 'live';
        if (($source === 'fixture') !== $isFixture) {
            throw new WorkflowException(__('Live and fixture imports are separate choices: this id does not belong to the selected source.'));
        }

        return $source === 'fixture' ? $this->importFixture($fhirId, $actor) : $this->importLive($fhirId, $actor);
    }

    private function importLive(string $fhirId, User $actor): ImagingCase
    {
        $p = $this->client->get('Patient/'.rawurlencode($fhirId));
        if (! $p['ok']) {
            throw new WorkflowException("Live read of Patient/{$fhirId} failed ({$p['reason']}). Nothing was imported. You can import a labeled offline fixture instead.");
        }
        $patient = $p['body'];
        if (($patient['resourceType'] ?? null) !== 'Patient' || (string) ($patient['id'] ?? '') !== $fhirId) {
            throw new WorkflowException("The server did not return Patient/{$fhirId} (unexpected resource type or id). Nothing was imported.");
        }

        $s = $this->client->get('ImagingStudy', ['patient' => $fhirId, '_count' => 5]);
        $studies = $s['ok'] ? self::classifyStudies($s['body'], $fhirId) : ['status' => 'failed', 'studies' => [], 'excluded' => 0, 'more' => false, 'reason' => $s['reason']];

        $detail = match ($studies['status']) {
            'partial' => 'SIIM FHIR (live, partial)',
            'failed' => 'SIIM FHIR (live) — ImagingStudy read failed',
            default => 'SIIM FHIR (live)',
        };

        return $this->createCase($actor, $patient, $studies, $detail, 'live');
    }

    private function importFixture(string $fhirId, User $actor): ImagingCase
    {
        $fx = self::fixtures();
        $patient = collect($fx['patients'])->firstWhere('id', $fhirId);
        if (! $patient) {
            throw new WorkflowException(__('Unknown offline fixture.'));
        }
        $bundle = ['resourceType' => 'Bundle', 'entry' => array_map(fn ($r) => ['resource' => $r], $fx['imagingStudies'][$fhirId] ?? [])];

        return $this->createCase($actor, $patient, self::classifyStudies($bundle, $fhirId), 'SIIM FHIR offline fixture (not from server)', 'fixture');
    }

    private function createCase(User $actor, array $patient, array $studies, string $sourceDetail, string $mode): ImagingCase
    {
        $summary = self::summarizePatient($patient);
        if (! $summary['birthDate']) {
            throw new WorkflowException(__('This FHIR patient has no usable birth date; it cannot be imported without inventing an age.'));
        }

        return DB::transaction(function () use ($actor, $summary, $studies, $sourceDetail, $mode, $patient) {
            $institution = $actor->institution;
            // Clinical sex is NOT derived from FHIR administrative gender: staff confirm it for sex-specific equations.
            $local = $this->factory->createPatient($institution, $summary['name'], $summary['birthDateAnchor'], 'U');
            $local->forceFill([
                'external_source' => 'siim_fhir',
                'external_id' => $patient['id'],
                'birth_date_precision' => $summary['birthDatePrecision'],
                'birth_date_raw' => $summary['birthDate'],
                'administrative_gender' => $summary['gender'],
            ])->save();
            $case = $this->factory->createCase($institution, $local, 'fhir', sandboxKey: $actor->sandbox_key);

            $value = match ($studies['status']) {
                'failed' => 'ImagingStudy retrieval failed — prior imaging unknown (not the same as "none").',
                'empty' => 'No ImagingStudy resources returned (empty result; prior imaging elsewhere is not excluded).',
                default => implode("\n", array_map(fn ($st) => self::summarizeStudy($st), $studies['studies']))
                    .($studies['status'] === 'partial' ? "\n(Partial: ".implode('; ', array_filter([
                        $studies['excluded'] ? "{$studies['excluded']} resource(s) excluded — wrong type, missing id or subject not this patient" : null,
                        $studies['more'] ? 'more results exist on the server than were read' : null,
                    ])).')' : ''),
            };
            $note = "Patient/{$patient['id']} · ImagingStudy: {$studies['status']}"
                .(isset($studies['reason']) && $studies['reason'] ? " ({$studies['reason']})" : '')
                .' · administrative gender: '.$summary['gender']
                .' · birth date as recorded: '.$summary['birthDate'].($summary['birthDatePrecision'] !== 'day' ? " ({$summary['birthDatePrecision']} precision)" : '')
                .' · read '.now()->toIso8601String();
            $this->facts->record($case, $actor, FactSource::Imported, [['key' => 'prior_imaging', 'value' => $value, 'note' => $note]], null, $sourceDetail);

            // No patient answers yet: the case goes to nursing, where missing items show as "not answered".
            $case->refresh();
            ImagingCase::where('id', $case->id)->where('version', $case->version)->update([
                'state' => CaseState::IntakeSubmitted->value, 'intake_submitted_at' => now(), 'version' => $case->version + 1,
            ]);
            $case->refresh();
            AuditLogger::record('fhir.imported', $actor, $case, ['patient', 'prior_imaging', $mode, 'imaging_study_'.$studies['status']], CaseState::Draft->value, CaseState::IntakeSubmitted->value);
            app(ScreeningEngine::class)->evaluateAndStore($case);

            return $case;
        });
    }

    /**
     * Validate an ImagingStudy search Bundle for one patient.
     *
     * @return array{status: 'retrieved'|'partial'|'empty', studies: list<array>, excluded: int, more: bool}
     */
    /** Reason when a search response is not a usable searchset Bundle (OperationOutcome, wrong type); null if fine. */
    public static function unexpectedBundle(mixed $body): ?string
    {
        if (! is_array($body)) {
            return 'unexpected response (not JSON)';
        }
        $type = $body['resourceType'] ?? null;
        if ($type === 'OperationOutcome') {
            $issue = $body['issue'][0] ?? [];

            return 'server returned an OperationOutcome ('.mb_substr(trim(($issue['severity'] ?? '').' '.($issue['code'] ?? '')), 0, 60).')';
        }
        if ($type !== 'Bundle' || ! in_array($body['type'] ?? 'searchset', ['searchset', 'collection'], true)) {
            return 'unexpected response ('.mb_substr((string) ($type ?? 'no resourceType'), 0, 40).')';
        }

        return null;
    }

    public static function classifyStudies(?array $bundle, string $patientId): array
    {
        if (self::unexpectedBundle($bundle) !== null) {
            return ['status' => 'failed', 'studies' => [], 'excluded' => 0, 'more' => false, 'reason' => self::unexpectedBundle($bundle)];
        }
        $valid = [];
        $excluded = 0;
        foreach (($bundle['entry'] ?? []) as $entry) {
            $r = $entry['resource'] ?? null;
            $subject = (string) ($r['subject']['reference'] ?? '');
            $ok = is_array($r) && ($r['resourceType'] ?? null) === 'ImagingStudy' && is_string($r['id'] ?? null) && $r['id'] !== ''
                && ($subject === "Patient/{$patientId}" || str_ends_with($subject, "/Patient/{$patientId}"));
            $ok ? $valid[] = $r : $excluded++;
        }
        $more = collect($bundle['link'] ?? [])->contains(fn ($l) => ($l['relation'] ?? null) === 'next')
            || (isset($bundle['total']) && is_int($bundle['total']) && $bundle['total'] > count($valid) + $excluded);

        $status = ($excluded > 0 || $more) ? 'partial' : ($valid ? 'retrieved' : 'empty');

        return ['status' => $status, 'studies' => $valid, 'excluded' => $excluded, 'more' => $more];
    }

    public static function summarizePatient(array $p): array
    {
        $name = $p['name'][0] ?? [];
        $text = $name['text'] ?? trim(implode(' ', $name['given'] ?? []).' '.($name['family'] ?? ''));
        [$raw, $precision, $anchor] = self::parseBirthDate($p['birthDate'] ?? null);

        return [
            'id' => (string) $p['id'],
            'name' => mb_substr($text !== '' ? $text : 'Unnamed synthetic patient', 0, 120),
            'birthDate' => $raw,                 // as recorded (YYYY, YYYY-MM or YYYY-MM-DD) — never padded for display
            'birthDatePrecision' => $precision,
            'birthDateAnchor' => $anchor,        // earliest possible day, internal only (age is computed as a range)
            'gender' => in_array($p['gender'] ?? null, ['male', 'female', 'other', 'unknown'], true) ? $p['gender'] : 'unknown',
        ];
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} [raw, precision, anchor date] */
    public static function parseBirthDate(mixed $value): array
    {
        $v = is_string($value) ? trim($value) : '';

        return match (true) {
            (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) => [$v, 'day', $v],
            (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v) => [$v, 'month', $v.'-01'],
            (bool) preg_match('/^\d{4}$/', $v) => [$v, 'year', $v.'-01-01'],
            default => [null, null, null],
        };
    }

    public static function summarizeStudy(array $s): string
    {
        $code = fn ($m) => is_array($m) ? ($m['coding'][0]['code'] ?? $m['code'] ?? null) : null; // R5 CodeableConcept or R4 Coding
        // Study-level modality first; many R5 studies only carry it per series (series[].modality).
        $modalities = collect($s['modality'] ?? [])->map($code)->filter()->unique()->implode('/')
            ?: collect($s['series'] ?? [])->map(fn ($se) => $code($se['modality'] ?? null))->filter()->unique()->implode('/');
        $date = isset($s['started']) ? substr((string) $s['started'], 0, 10) : 'date unknown';

        return trim("{$date} · ".($modalities ?: 'modality not stated').' · '.mb_substr((string) ($s['description'] ?? 'no description'), 0, 120).' (ImagingStudy/'.($s['id'] ?? '?').')');
    }

    public static function fixtures(): array
    {
        return json_decode(file_get_contents(database_path('seeders/data/siim-fhir-fixtures.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
