<?php

namespace App\Domain\Mri;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CaseAccess;
use App\Domain\Cases\FactService;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\WorkflowException;
use App\Enums\Role;
use App\Models\ImagingCase;
use App\Models\MriImplant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * MRI Safety Navigator (Sprint 5). Structured, manual recording of what staff verified about each implant/device.
 *
 * - Nothing is looked up automatically: no external service is queried (there is no authorized integration);
 *   staff consult the official labeling or reference sites themselves and transcribe what they verified.
 * - Records are append-only: every change creates a new revision that supersedes the previous one, so a
 *   verification never survives a later edit ("changes after review" reset it).
 * - Verification is a separate, explicit act by an authorized professional (radiologist acting as MR safety
 *   reviewer in this demo), refused unless the record is complete. It is never inferred.
 * - Every change bumps the case version, marks stale decisions and re-evaluates the deterministic engine.
 */
class MriSafetyService
{
    public const EDITOR_ROLES = [Role::Nurse, Role::Technologist, Role::Radiologist];

    public const VERIFIER_ROLES = [Role::Radiologist];

    public const DOC_KINDS = ['manufacturer_labeling', 'implant_card', 'operative_note', 'reference_database', 'institutional_policy', 'other'];

    public function __construct(private readonly FactService $facts) {}

    public static function normalize(array $in): array
    {
        $s = fn ($k, $max = 255) => isset($in[$k]) && trim((string) $in[$k]) !== '' ? mb_substr(trim((string) $in[$k]), 0, $max) : null;
        $docs = collect($in['documentation'] ?? [])->filter(fn ($d) => is_array($d) && trim((string) ($d['title'] ?? '')) !== '')
            ->map(fn ($d) => [
                'title' => mb_substr(trim((string) $d['title']), 0, 255),
                'url' => isset($d['url']) && preg_match('#^https?://#i', (string) $d['url']) ? mb_substr((string) $d['url'], 0, 500) : null,
                'kind' => in_array($d['kind'] ?? null, self::DOC_KINDS, true) ? $d['kind'] : 'other',
                'accessedOn' => isset($d['accessedOn']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d['accessedOn']) ? $d['accessedOn'] : null,
            ])->values()->take(10)->all();

        return [
            'category' => in_array($in['category'] ?? null, MriImplant::CATEGORIES, true) ? $in['category'] : 'unknown',
            'patient_description' => $s('patient_description', 1000),
            'manufacturer' => $s('manufacturer'),
            'model' => $s('model'),
            'catalog_ref' => $s('catalog_ref'),
            'components' => $s('components', 1000),
            'body_location' => $s('body_location'),
            'implanted_on' => $s('implanted_on', 32),
            'match_type' => in_array($in['match_type'] ?? null, MriImplant::MATCH_TYPES, true) ? $in['match_type'] : 'none',
            'recorded_status' => in_array($in['recorded_status'] ?? null, MriImplant::STATUSES, true) ? $in['recorded_status'] : 'UNVERIFIED',
            'conditions' => $s('conditions', 2000),
            'local_scanner' => $s('local_scanner', 1000),
            'documentation' => $docs,
            'conflict' => (bool) ($in['conflict'] ?? false),
            'conflict_note' => $s('conflict_note', 1000),
        ];
    }

    public function add(ImagingCase $case, User $by, array $input, int $expectedVersion): MriImplant
    {
        $this->authorizeEditor($case, $by);

        return $this->write($case, $by, $expectedVersion, function () use ($case, $by, $input) {
            $no = (int) MriImplant::where('imaging_case_id', $case->id)->max('record_no') + 1;

            return MriImplant::create(self::normalize($input) + [
                'imaging_case_id' => $case->id, 'record_no' => $no, 'revision' => 1, 'source' => 'staff_documented',
                'author_id' => $by->id, 'case_version' => $case->version + 1,
            ]);
        }, 'mri.implant_added');
    }

    /** New revision of an implant record; any verification on the previous revision does not carry over. */
    public function revise(ImagingCase $case, MriImplant $current, User $by, array $input, int $expectedVersion): MriImplant
    {
        $this->authorizeEditor($case, $by);

        return $this->write($case, $by, $expectedVersion, function () use ($case, $current, $by, $input) {
            $current = $this->current($case, $current);
            $current->update(['status' => 'superseded']);

            return MriImplant::create(self::normalize($input) + [
                'imaging_case_id' => $case->id, 'record_no' => $current->record_no, 'revision' => $current->revision + 1,
                'supersedes_id' => $current->id, 'source' => 'staff_documented', 'author_id' => $by->id, 'case_version' => $case->version + 1,
            ]);
        }, 'mri.implant_revised');
    }

    public function remove(ImagingCase $case, MriImplant $current, User $by, string $reason, int $expectedVersion): void
    {
        $this->authorizeEditor($case, $by);
        if (trim($reason) === '') {
            throw new WorkflowException(__('A reason is required.'));
        }
        $this->write($case, $by, $expectedVersion, function () use ($case, $current, $reason) {
            $current = $this->current($case, $current);
            $current->update(['status' => 'removed', 'verification_note' => mb_substr('Removed: '.$reason, 0, 1000)]);

            return $current;
        }, 'mri.implant_removed');
    }

    /** Explicit verification by an authorized professional, refused while anything is missing or conflicting. */
    public function verify(ImagingCase $case, MriImplant $current, User $by, string $note, int $expectedVersion, bool $conditionsChecked = false): MriImplant
    {
        if (! in_array($by->role, self::VERIFIER_ROLES, true)) {
            abort(403);
        }
        if ($current->recorded_status === 'MR_CONDITIONAL' && ! $conditionsChecked) {
            throw new WorkflowException(__('Confirm that you checked each labeled condition against the local scanner before verifying.'));
        }
        $this->authorizeEditor($case, $by);
        if (trim($note) === '') {
            throw new WorkflowException(__('A verification note is required.'));
        }
        if ($missing = self::missingForVerification($current)) {
            throw new WorkflowException(__('Cannot verify yet. Missing or conflicting: :items.', ['items' => implode(', ', $missing)]));
        }

        return $this->write($case, $by, $expectedVersion, function () use ($case, $current, $by, $note) {
            $current = $this->current($case, $current);
            $current->update(['verification' => 'VERIFIED', 'verified_by' => $by->id, 'verified_at' => now(), 'verification_note' => mb_substr($note, 0, 1000)]);

            return $current;
        }, 'mri.implant_verified');
    }

    /** What still prevents verification of this record (labels, translated). */
    public static function missingForVerification(MriImplant $i): array
    {
        $m = [];
        if (trim((string) $i->manufacturer) === '' || trim((string) $i->model) === '') {
            $m[] = __('exact manufacturer and model');
        }
        if ($i->match_type !== 'exact') {
            $m[] = __('an exact match to the documentation (a generic match is not enough)');
        }
        if ($i->recorded_status === 'UNVERIFIED') {
            $m[] = __('MR status transcribed from the documentation');
        }
        if (! $i->hasDocumentation()) {
            $m[] = __('at least one documentation source');
        }
        if ($i->recorded_status === 'MR_CONDITIONAL' && (trim((string) $i->conditions) === '' || trim((string) $i->local_scanner) === '')) {
            $m[] = __('labeled conditions and the local scanner');
        }
        if ($i->conflict) {
            $m[] = __('an unresolved conflict');
        }

        return $m;
    }

    private function authorizeEditor(ImagingCase $case, User $by): void
    {
        abort_unless(CaseAccess::canView($by, $case) && in_array($by->role, self::EDITOR_ROLES, true), 403);
        if ($case->modality !== 'MR') {
            throw new WorkflowException(__('The MRI Safety Navigator applies to MR orders only.'));
        }
        if ($case->state->isTerminal()) {
            throw new WorkflowException(__('This case is closed (:state). Its facts can no longer be changed.', ['state' => $case->state->label()]));
        }
    }

    private function current(ImagingCase $case, MriImplant $i): MriImplant
    {
        $fresh = MriImplant::where('id', $i->id)->where('imaging_case_id', $case->id)->first();
        if (! $fresh || $fresh->status !== 'active') {
            throw new WorkflowException(__('This implant record changed since you opened it. Review the current version and try again.'));
        }

        return $fresh;
    }

    private function write(ImagingCase $case, User $by, int $expectedVersion, callable $fn, string $event): MriImplant
    {
        return DB::transaction(function () use ($case, $by, $expectedVersion, $fn, $event) {
            $case->refresh();
            if ($case->version !== $expectedVersion) {
                throw WorkflowException::stale();
            }
            $row = $fn();
            $this->facts->bumpVersion($case);
            AuditLogger::record($event, $by, $case, ['implant #'.$row->record_no]);
            $this->facts->invalidateDecisionsIfNeeded($case, $by);
            app(ScreeningEngine::class)->evaluateAndStore($case->refresh());

            return $row;
        });
    }
}
