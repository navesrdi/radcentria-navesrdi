<?php

namespace App\Domain\Fhir;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Workflow\CaseState;
use App\Models\ImagingCase;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Reads one synthetic Patient plus linked ImagingStudy resources and imports them as a new case with
 * provenance "Imported · SIIM FHIR (live)" — or, when the server is unavailable, from clearly labeled
 * local fixtures ("offline fixture"). Never presents fixture data as live.
 */
class FhirImporter
{
    public function __construct(private readonly SiimFhirClient $client, private readonly ScenarioFactory $factory, private readonly FactService $facts) {}

    /** @return array{mode: 'live'|'offline', reason: ?string, patients: list<array>} */
    public function listPatients(): array
    {
        $r = $this->client->get('Patient', ['name' => 'SIIM', '_count' => 10]);
        if ($r['ok']) {
            $patients = collect($r['body']['entry'] ?? [])
                ->map(fn ($e) => $e['resource'] ?? null)
                ->filter(fn ($p) => ($p['resourceType'] ?? null) === 'Patient' && isset($p['id']))
                ->map(fn ($p) => self::summarizePatient($p))
                ->values()->all();

            return ['mode' => 'live', 'reason' => null, 'patients' => $patients];
        }

        return ['mode' => 'offline', 'reason' => $r['reason'], 'patients' => array_map(fn ($p) => self::summarizePatient($p), self::fixtures()['patients'])];
    }

    public function import(string $fhirId, User $actor): ImagingCase
    {
        $mode = 'offline';
        $reason = null;
        $patient = null;
        $studies = [];

        if (! str_starts_with($fhirId, 'offline-fixture-')) {
            $p = $this->client->get('Patient/'.rawurlencode($fhirId));
            if ($p['ok'] && ($p['body']['resourceType'] ?? null) === 'Patient') {
                $patient = $p['body'];
                $s = $this->client->get('ImagingStudy', ['patient' => $fhirId, '_count' => 5]);
                $studies = $s['ok'] ? collect($s['body']['entry'] ?? [])->pluck('resource')->filter()->values()->all() : [];
                $mode = 'live';
                if (! $s['ok']) {
                    $reason = 'ImagingStudy read failed: '.$s['reason'];
                }
            } else {
                $reason = $p['reason'] ?? 'Patient not found';
            }
        }
        if (! $patient) {
            $fx = self::fixtures();
            $patient = collect($fx['patients'])->firstWhere('id', $fhirId) ?? $fx['patients'][0];
            $studies = $fx['imagingStudies'][$patient['id']] ?? [];
            $mode = 'offline';
        }

        $summary = self::summarizePatient($patient);
        if (! $summary['birthDate']) {
            throw new \App\Domain\Workflow\WorkflowException('This FHIR patient has no birth date; it cannot be imported without inventing an age.');
        }
        $label = $mode === 'live' ? 'SIIM FHIR (live)' : 'SIIM FHIR offline fixture (not from server)';

        return DB::transaction(function () use ($actor, $summary, $studies, $label, $mode, $reason, $patient) {
            $institution = $actor->institution;
            $local = $this->factory->createPatient($institution, $summary['name'], $summary['birthDate'], $summary['sex'] ?? 'U');
            $local->forceFill(['external_source' => 'siim_fhir', 'external_id' => $patient['id']])->save();
            $case = $this->factory->createCase($institution, $local, 'fhir', sandboxKey: $actor->sandbox_key);

            $lines = array_map(fn ($s) => self::summarizeStudy($s), $studies);
            $this->facts->record($case, $actor, FactSource::Imported, [[
                'key' => 'prior_imaging',
                'value' => $lines ? implode("\n", $lines) : 'No ImagingStudy resources returned',
                'note' => "Patient/{$patient['id']}".($reason ? " · {$reason}" : ''),
            ]], null, $label);

            // No patient answers yet: the case goes to nursing, where missing items show as "not answered".
            $case->refresh();
            ImagingCase::where('id', $case->id)->where('version', $case->version)->update([
                'state' => CaseState::IntakeSubmitted->value, 'intake_submitted_at' => now(), 'version' => $case->version + 1,
            ]);
            $case->refresh();
            AuditLogger::record('fhir.imported', $actor, $case, ['patient', 'prior_imaging', $mode], CaseState::Draft->value, CaseState::IntakeSubmitted->value);
            app(\App\Domain\Screening\ScreeningEngine::class)->evaluateAndStore($case);

            return $case;
        });
    }

    public static function summarizePatient(array $p): array
    {
        $name = $p['name'][0] ?? [];
        $text = $name['text'] ?? trim(implode(' ', $name['given'] ?? []).' '.($name['family'] ?? ''));

        return [
            'id' => (string) $p['id'],
            'name' => mb_substr($text !== '' ? $text : 'Unnamed synthetic patient', 0, 120),
            'birthDate' => isset($p['birthDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['birthDate']) ? $p['birthDate'] : (isset($p['birthDate']) && preg_match('/^\d{4}$/', $p['birthDate']) ? $p['birthDate'].'-01-01' : null),
            'sex' => match ($p['gender'] ?? null) {
                'male' => 'M',
                'female' => 'F',
                default => null,
            },
            'gender' => $p['gender'] ?? 'unknown',
        ];
    }

    public static function summarizeStudy(array $s): string
    {
        $modalities = collect($s['modality'] ?? [])->map(fn ($m) => $m['coding'][0]['code'] ?? $m['code'] ?? null)->filter()->implode('/');
        $date = isset($s['started']) ? substr((string) $s['started'], 0, 10) : 'date unknown';

        return trim("{$date} · ".($modalities ?: 'modality ?').' · '.mb_substr((string) ($s['description'] ?? 'no description'), 0, 120).' (ImagingStudy/'.($s['id'] ?? '?').')');
    }

    public static function fixtures(): array
    {
        return json_decode(file_get_contents(database_path('seeders/data/siim-fhir-fixtures.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
