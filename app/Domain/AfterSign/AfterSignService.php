<?php

namespace App\Domain\AfterSign;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CaseAccess;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowException;
use App\Enums\Role;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\ReportVersion;
use App\Models\User;
use App\Support\Tx;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * AfterSign Lite: report lifecycle (pending → preliminary → final → amended) and closed-loop communication of
 * actionable recommendations. Every step is a human action except the draft extraction; nothing is sent outside
 * the platform (referring physician = labeled demo inbox). All checks are server-side.
 */
class AfterSignService
{
    public const REPORT_STATES = [CaseState::AcquisitionComplete, CaseState::Complete];

    public function __construct(private readonly RecommendationExtractor $extractor) {}

    public static function enabled(): bool
    {
        return (bool) config('radcentria.aftersign.enabled');
    }

    public function latest(ImagingCase $case): ?ReportVersion
    {
        return ReportVersion::where('imaging_case_id', $case->id)->orderByDesc('version')->first();
    }

    /**
     * "No follow-up needed" holds only for the version a radiologist confirmed it on, by identity: the CURRENT
     * (highest-numbered) version must be signed and carry its own confirmation. An addendum/amendment never inherits
     * it, not even one signed in the same second (no timestamp comparison).
     */
    public static function noFollowupConfirmed(ImagingCase $case): bool
    {
        $latest = ReportVersion::where('imaging_case_id', $case->id)->orderByDesc('version')->first();

        return $latest !== null && $latest->isSigned() && $latest->no_followup_confirmed_at !== null;
    }

    /**
     * Statuses that describe the CURRENT follow-up loop: every item of the current report version, plus items of
     * earlier versions that are still open obligations (communicated/acknowledged/follow-up pending — flagged by the
     * amendment). Closed items of earlier versions (resolved, rejected, superseded) stay in the history but never make
     * a newer version look reviewed, dismissed or completed. Identity (report_version_id), never timestamps.
     *
     * @return Collection<int, string>
     */
    public static function currentLoopStatuses(ImagingCase $case): Collection
    {
        $latestId = ReportVersion::where('imaging_case_id', $case->id)->orderByDesc('version')->value('id');

        return FollowupItem::where('imaging_case_id', $case->id)
            ->where(fn ($q) => $q->where('report_version_id', $latestId)->orWhereIn('status', ['COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING']))
            ->orderBy('id')->pluck('status');
    }

    // ---------- Report lifecycle ----------

    /**
     * Preliminary or final report. A signed (final/amended) report can only change through amend().
     * $seenId/$seenVersion: the report version the radiologist was looking at (null, null when there was none). If
     * another version was saved meanwhile, the request is refused as stale (409): a draft written on top of an
     * older version never silently replaces, or signs over, a newer one. An identical repeated request (double
     * click, browser retry) returns the version it already created instead of creating another one.
     */
    public function saveReport(ImagingCase $case, User $user, string $body, string $status, ?int $seenId = null, ?int $seenVersion = null): ReportVersion
    {
        $this->authorize($case, $user, [Role::Radiologist]);
        if (! in_array($case->state, self::REPORT_STATES, true)) {
            throw new WorkflowException(__('A report can be added after the (simulated) acquisition.'));
        }
        if (! in_array($status, ['preliminary', 'final'], true) || trim($body) === '') {
            throw new WorkflowException(__('Enter the report text and choose preliminary or final.'));
        }

        $body = mb_substr(trim($body), 0, 10000);
        $r = Tx::run(function () use ($case, $user, $body, $status, $seenId, $seenVersion) {
            $latest = $this->latest($case);
            if ($this->isReplay($latest, $user, $seenId, $seenVersion, ['status' => $status, 'body' => $body])) {
                return $latest;
            }
            $this->requireSeen($latest, $seenId, $seenVersion);
            if ($latest?->isSigned()) {
                throw new WorkflowException(__('This report is already signed. Use "Amend report" — the signed version is preserved.'));
            }
            $r = ReportVersion::create([
                'imaging_case_id' => $case->id,
                'version' => ($latest?->version ?? 0) + 1,
                'status' => $status,
                'body' => $body,
                'author_id' => $user->id,
                'supersedes_id' => $latest?->id,
                'signed_at' => $status === 'final' ? now() : null,
            ]);
            AuditLogger::record('report.'.$status, $user, $case, ['report_v'.$r->version]);

            return $r;
        });
        // Draft extraction after commit: no model call while holding the database write lock. Not on a replay.
        if ($status === 'final' && $r->wasRecentlyCreated) {
            $this->runExtraction($case, $user, $r);
        }

        return $r;
    }

    /**
     * Amend a signed report: new version; earlier items are superseded or flagged, never silently rewritten.
     * Only the version the radiologist saw can be amended (stale → 409); an identical repeat returns the amendment.
     * The seen version may be omitted only by internal callers (seeding, tests); every HTTP request sends it.
     */
    public function amend(ImagingCase $case, User $user, string $body, string $reason, ?int $seenId = null, ?int $seenVersion = null): ReportVersion
    {
        $this->authorize($case, $user, [Role::Radiologist]);
        if (trim($body) === '' || trim($reason) === '') {
            throw new WorkflowException(__('An amendment needs the corrected text and a reason.'));
        }
        $body = mb_substr(trim($body), 0, 10000);
        $reason = mb_substr(trim($reason), 0, 1000);
        $checkSeen = $seenId !== null || $seenVersion !== null;

        $r = Tx::run(function () use ($case, $user, $body, $reason, $seenId, $seenVersion, $checkSeen) {
            $latest = $this->latest($case);
            if ($checkSeen) {
                if ($this->isReplay($latest, $user, $seenId, $seenVersion, ['status' => 'amended', 'body' => $body, 'amendment_reason' => $reason])) {
                    return $latest;
                }
                $this->requireSeen($latest, $seenId, $seenVersion);
            }
            if (! $latest?->isSigned()) {
                throw new WorkflowException(__('Only a signed (final) report can be amended.'));
            }
            $r = ReportVersion::create([
                'imaging_case_id' => $case->id,
                'version' => $latest->version + 1,
                'status' => 'amended',
                'body' => $body,
                'amendment_reason' => $reason,
                'author_id' => $user->id,
                'supersedes_id' => $latest->id,
                'signed_at' => now(),
            ]);
            AuditLogger::record('report.amended', $user, $case, ['report_v'.$r->version]);

            // Not yet communicated: superseded (can no longer be sent). Already communicated: flagged for review.
            FollowupItem::where('imaging_case_id', $case->id)->where('report_version_id', '!=', $r->id)
                ->whereIn('status', ['AWAITING_REVIEW', 'APPROVED'])
                ->update(['status' => 'SUPERSEDED', 'review_note' => "Superseded by report amendment v{$r->version}", 'updated_at' => now()]);
            FollowupItem::where('imaging_case_id', $case->id)->where('report_version_id', '!=', $r->id)
                ->whereIn('status', ['COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING'])
                ->update(['amendment_flag' => true, 'review_note' => "Report amended (v{$r->version}) after this was communicated: review whether a corrected communication is needed.", 'updated_at' => now()]);

            return $r;
        });
        if ($r->wasRecentlyCreated) {
            $this->runExtraction($case, $user, $r);
        }

        return $r;
    }

    /** A due date suggestion only when the report states a single explicit interval ("in 3 months"); ranges are left to the clinician. */
    public static function suggestDueDate(?string $interval, ?\DateTimeInterface $from): ?string
    {
        if (! $interval || ! $from || ! preg_match('/^(?:in|within|after)?\s*(\d+)\s*(day|week|month|year)s?$/i', trim($interval), $m)) {
            return null;
        }

        return CarbonImmutable::instance($from)->add((int) $m[1], strtolower($m[2]))->toDateString();
    }

    /**
     * Release a signed report to the patient portal (simulated institutional release policy: clinician release).
     * The radiologist releases exactly the version they saw ($seenId AND $seenVersion). Validated in one transaction:
     * it must still be the latest version (not superseded by an amendment), signed, on a reportable case, and the
     * user must still be allowed to act. Anything else is a recoverable 409 — a different version is never published.
     * Repeating the same release is harmless: it returns without changing the release time or auditing twice.
     *
     * @return bool true when this call released it, false when it was already released (idempotent replay)
     */
    public function release(ImagingCase $case, User $user, int $seenId, int $seenVersion): bool
    {
        $this->authorize($case, $user, [Role::Radiologist]);

        return Tx::run(function () use ($case, $user, $seenId, $seenVersion) {
            $latest = $this->latest($case);
            $this->requireSeen($latest, $seenId, $seenVersion);
            $this->requireReportable($case);
            if (! $latest->isSigned()) {
                throw new WorkflowException(__('Only a signed report can be released to the patient.'));
            }
            if ($latest->released_at !== null) {
                return false;
            }
            // Compare-and-swap on the exact version: never a different (newer or older) one.
            $done = ReportVersion::where('id', $seenId)->where('version', $seenVersion)->where('imaging_case_id', $case->id)
                ->whereIn('status', ['final', 'amended'])->whereNull('released_at')
                ->update(['released_at' => now(), 'released_by' => $user->id]);
            if ($done !== 1) {
                throw WorkflowException::stale();
            }
            AuditLogger::record('report.released', $user, $case, ['report_v'.$latest->version]);

            return true;
        });
    }

    /**
     * R08: a radiologist explicitly confirms that the signed report THEY SAW needs no follow-up (never automatic).
     * Same version rules as release(); refused while open items exist. Idempotent per version.
     *
     * @return bool true when recorded now, false when this version was already confirmed (replay)
     */
    public function confirmNoFollowup(ImagingCase $case, User $user, int $seenId, int $seenVersion): bool
    {
        $this->authorize($case, $user, [Role::Radiologist]);

        return Tx::run(function () use ($case, $user, $seenId, $seenVersion) {
            $latest = $this->latest($case);
            $this->requireSeen($latest, $seenId, $seenVersion);
            $this->requireReportable($case);
            abort_unless($latest->isSigned(), 422);
            if (FollowupItem::where('imaging_case_id', $case->id)->whereIn('status', ['AWAITING_REVIEW', 'APPROVED', 'COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING'])->exists()) {
                throw new WorkflowException(__('Open follow-up items exist: resolve or reject them first.'));
            }
            // Bound to this exact version row (id AND number), never inferred from timestamps; a newer version
            // starts unconfirmed. Compare-and-swap: a repeat (or a concurrent click) records nothing twice.
            $done = ReportVersion::where('id', $seenId)->where('version', $seenVersion)->where('imaging_case_id', $case->id)
                ->whereIn('status', ['final', 'amended'])->whereNull('no_followup_confirmed_at')
                ->update(['no_followup_confirmed_at' => now(), 'no_followup_confirmed_by' => $user->id]);
            if ($done !== 1) {
                return false;
            }
            AuditLogger::record('aftersign.no_followup_confirmed', $user, $case, ['report_v'.$latest->version]);

            return true;
        });
    }

    /** (Re)run draft extraction on a signed version; creates AWAITING_REVIEW items only. */
    public function runExtraction(ImagingCase $case, User $user, ?ReportVersion $report = null): array
    {
        $this->authorize($case, $user, [Role::Radiologist]);
        $report ??= $this->latest($case);
        if (! $report?->isSigned()) {
            throw new WorkflowException(__('Extraction runs on a signed (final or amended) report.'));
        }
        if ($report->id !== $this->latest($case)?->id) {
            throw new WorkflowException(__('Only the latest report version can be reviewed.'));
        }
        // The (possibly slow) AI call runs OUTSIDE any transaction; its result is accepted only if the report is
        // still the latest signed version afterwards (Sprint 5, 7.3). Otherwise nothing is created for a superseded
        // version and the reviewer is asked to run it again — the base version is never silently renewed.
        $result = $this->extractor->extract($report);

        $accepted = Tx::run(function () use ($case, $user, $report, $result) {
            $latest = $this->latest($case);
            if ($latest?->id !== $report->id || ! $latest->isSigned()) {
                return null;
            }
            // Re-running replaces earlier unreviewed drafts of the same version (approved or later items stay).
            FollowupItem::where('report_version_id', $report->id)->where('status', 'AWAITING_REVIEW')->whereIn('origin', ['ai', 'offline_rules'])
                ->update(['status' => 'SUPERSEDED', 'review_note' => 'Replaced by a new extraction run', 'updated_at' => now()]);
            foreach ($result['items'] as $it) {
                FollowupItem::create($it + [
                    'imaging_case_id' => $case->id,
                    'report_version_id' => $report->id,
                    'origin' => $result['origin'],
                    'status' => 'AWAITING_REVIEW',
                ]);
            }
            $report->update(['extraction_status' => $result['status'], 'extraction_origin' => $result['origin']]);
            AuditLogger::record('aftersign.extracted', $user, $case, [$result['origin'], $result['status'], 'items:'.count($result['items'])]);

            return $result;
        });
        if ($accepted === null) {
            // Audited outside the transaction so the record survives.
            AuditLogger::record('aftersign.extraction_discarded', $user, $case, ['report_v'.$report->version]);
            throw new WorkflowException(__('The report changed while the extraction was running. Nothing was created; run it again on the latest version.'));
        }

        return $accepted;
    }

    // ---------- Communication tasks ----------

    /**
     * A clinician's manual draft is bound to the signed version they wrote it against ($seenId AND $seenVersion, from
     * the page), never to "whatever is latest now". If that version is no longer the current one (amended meanwhile),
     * the request is refused as stale (recoverable 409) and nothing is created. An identical repeat (double click,
     * retry) returns the draft it already created.
     */
    public function createManual(ImagingCase $case, User $user, array $data, int $seenId, int $seenVersion): FollowupItem
    {
        $this->authorize($case, $user, [Role::Radiologist]);
        $excerpt = trim((string) ($data['excerpt'] ?? ''));
        $fields = [
            'kind' => array_key_exists($data['kind'] ?? '', FollowupItem::KINDS) ? $data['kind'] : 'follow_up_imaging',
            'excerpt' => $excerpt !== '' ? $excerpt : '(no excerpt — entered by the radiologist)',
            'recommendation' => mb_substr(trim((string) ($data['recommendation'] ?? '')), 0, 2000),
            'recipient' => in_array($data['recipient'] ?? '', ['referring_physician', 'patient', 'both'], true) ? $data['recipient'] : 'referring_physician',
        ];

        return Tx::run(function () use ($case, $user, $excerpt, $fields, $seenId, $seenVersion) {
            $report = $this->latest($case);
            $this->requireSeen($report, $seenId, $seenVersion);
            if (! $report->isSigned()) {
                throw new WorkflowException(__('Add follow-up items to a signed report.'));
            }
            if ($excerpt !== '' && ! str_contains(preg_replace('/\s+/u', ' ', $report->body), preg_replace('/\s+/u', ' ', $excerpt))) {
                throw new WorkflowException(__('The supporting excerpt must be copied exactly from the signed report.'));
            }
            $same = FollowupItem::where('imaging_case_id', $case->id)->where('report_version_id', $report->id)
                ->where('origin', 'manual')->where('status', 'AWAITING_REVIEW')->where($fields)->first();
            if ($same) {
                return $same; // the same draft sent twice (double click / retry)
            }
            $item = FollowupItem::create($fields + [
                'imaging_case_id' => $case->id,
                'report_version_id' => $report->id, // === $seenId, checked above in this transaction
                'origin' => 'manual',
                'ai_status' => 'not_applicable',
                'status' => 'AWAITING_REVIEW',
            ]);
            AuditLogger::record('aftersign.item_created', $user, $case, ['manual', 'report_v'.$report->version]);

            return $item;
        });
    }

    /** $seenId/$seenVersion: the report version the item was shown with. Stale → 409; identical repeat → no-op. */
    public function approve(FollowupItem $item, User $user, array $data, int $seenId, int $seenVersion): FollowupItem
    {
        $case = $item->imagingCase;
        $this->authorize($case, $user, [Role::Radiologist]);
        $this->requireItemSeen($item, $seenId, $seenVersion);
        if ($item->status === 'APPROVED' && $item->approved_by === $user->id && $item->recipient === ($data['recipient'] ?? null)
            && $item->recommendation === mb_substr(trim((string) ($data['recommendation'] ?? '')), 0, 2000)) {
            return $item; // the same approval sent twice (double click / retry)
        }
        $this->requireStatus($item, ['AWAITING_REVIEW']);
        $this->requireLatestVersion($item);
        $recipient = in_array($data['recipient'] ?? '', ['referring_physician', 'patient', 'both'], true) ? $data['recipient'] : null;
        $recommendation = trim((string) ($data['recommendation'] ?? ''));
        if (! $recipient || $recommendation === '' || empty($data['responsible_role'])) {
            throw new WorkflowException(__('Confirm the recipient, the communication text and who is responsible for the follow-up.'));
        }
        $patientMessage = trim((string) ($data['patient_message'] ?? ''));
        if (in_array($recipient, ['patient', 'both'], true) && $patientMessage === '') {
            throw new WorkflowException(__('Write (or confirm) the plain-language message the patient will see.'));
        }
        $dueDate = ! empty($data['due_date']) ? CarbonImmutable::parse($data['due_date'])->toDateString() : null;

        $this->conditional($item, ['AWAITING_REVIEW'], [$seenId, $seenVersion], [
            'recipient' => $recipient,
            'recommendation' => mb_substr($recommendation, 0, 2000),
            'patient_message' => $patientMessage !== '' ? mb_substr($patientMessage, 0, 1000) : null,
            'responsible_role' => mb_substr((string) $data['responsible_role'], 0, 60),
            'due_date' => $dueDate,
            'status' => 'APPROVED',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);
        AuditLogger::record('aftersign.approved', $user, $case, ['item:'.$item->id, $recipient]);

        return $item->refresh();
    }

    public function reject(FollowupItem $item, User $user, string $reason): FollowupItem
    {
        $this->authorize($item->imagingCase, $user, [Role::Radiologist]);
        $this->requireStatus($item, ['AWAITING_REVIEW', 'APPROVED']);
        if (trim($reason) === '') {
            throw new WorkflowException(__('Give a reason for rejecting this item.'));
        }
        $this->conditional($item, ['AWAITING_REVIEW', 'APPROVED'], null, ['status' => 'REJECTED', 'review_note' => mb_substr(trim($reason), 0, 1000)]);
        AuditLogger::record('aftersign.rejected', $user, $item->imagingCase, ['item:'.$item->id]);

        return $item->refresh();
    }

    /** Send through the in-platform channels only: demo inbox (referring physician) and/or the patient portal. */
    public function communicate(FollowupItem $item, User $user, int $seenId, int $seenVersion): FollowupItem
    {
        $this->authorize($item->imagingCase, $user, [Role::Radiologist]);
        $this->requireItemSeen($item, $seenId, $seenVersion);
        if ($item->communicated_at !== null && $item->communicated_by === $user->id) {
            return $item; // already sent by this radiologist: a repeated request never sends twice
        }
        $this->requireStatus($item, ['APPROVED']);
        $this->requireLatestVersion($item);
        $this->conditional($item, ['APPROVED'], [$seenId, $seenVersion], ['status' => 'COMMUNICATED', 'communicated_by' => $user->id, 'communicated_at' => now()]);
        AuditLogger::record('aftersign.communicated', $user, $item->imagingCase, ['item:'.$item->id, $item->recipient]);

        return $item->refresh();
    }

    /** Simulated referring-physician acknowledgment from the labeled demo inbox. */
    public function acknowledgePhysician(FollowupItem $item, User $user): FollowupItem
    {
        $this->authorize($item->imagingCase, $user, [Role::Radiologist, Role::Nurse]);
        $this->requireStatus($item, ['COMMUNICATED']);
        if (! $item->includesPhysician() || $item->physician_ack_at) {
            throw new WorkflowException(__('Nothing to acknowledge for the referring physician.'));
        }
        $item->update(['physician_ack_at' => now(), 'physician_ack_by' => $user->id]);
        AuditLogger::record('aftersign.physician_acknowledged', $user, $item->imagingCase, ['item:'.$item->id, 'simulated']);

        return $this->settleAcknowledgment($item->refresh());
    }

    public function acknowledgePatient(FollowupItem $item, User $user): FollowupItem
    {
        abort_unless($user->role === Role::Patient && CaseAccess::canView($user, $item->imagingCase), 403);
        $this->requireStatus($item, ['COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING']);
        if (! $item->includesPatient() || $item->patient_ack_at) {
            throw new WorkflowException(__('Nothing to acknowledge.'));
        }
        $item->update(['patient_ack_at' => now()]);
        AuditLogger::record('aftersign.patient_acknowledged', $user, $item->imagingCase, ['item:'.$item->id]);

        return $this->settleAcknowledgment($item->refresh());
    }

    public function resolve(FollowupItem $item, User $user, string $resolution): FollowupItem
    {
        $this->authorize($item->imagingCase, $user, [Role::Radiologist, Role::Nurse]);
        $this->requireStatus($item, ['ACKNOWLEDGED', 'FOLLOW_UP_PENDING']);
        if (trim($resolution) === '') {
            throw new WorkflowException(__('Describe how the follow-up was resolved.'));
        }
        $item->update(['status' => 'RESOLVED', 'resolved_at' => now(), 'resolved_by' => $user->id, 'resolution' => mb_substr(trim($resolution), 0, 1000)]);
        AuditLogger::record('aftersign.resolved', $user, $item->imagingCase, ['item:'.$item->id]);

        return $item->refresh();
    }

    /** Acknowledged only when every included recipient has acknowledged; then follow-up pending if a due date exists. */
    private function settleAcknowledgment(FollowupItem $item): FollowupItem
    {
        $done = (! $item->includesPhysician() || $item->physician_ack_at) && (! $item->includesPatient() || $item->patient_ack_at);
        if ($done && $item->status === 'COMMUNICATED') {
            $item->update(['status' => $item->due_date ? 'FOLLOW_UP_PENDING' : 'ACKNOWLEDGED']);
        }

        return $item->refresh();
    }

    private function authorize(ImagingCase $case, User $user, array $roles): void
    {
        abort_unless(self::enabled(), 404);
        abort_unless(in_array($user->role, $roles, true) && CaseAccess::canView($user, $case), 403);
    }

    private function requireStatus(FollowupItem $item, array $statuses): void
    {
        if (! in_array($item->status, $statuses, true)) {
            throw new WorkflowException(__('This item is :status; that action is not available.', ['status' => __(FollowupItem::STATUSES[$item->status] ?? $item->status)]));
        }
    }

    /**
     * Conditional, transactional status change (Sprint 5, 7.3): applied only if the item is still in one of the
     * expected statuses (and, when required, still on the latest report version) at write time. A concurrent
     * amendment or another reviewer's action makes it fail cleanly instead of being overwritten.
     */
    private function conditional(FollowupItem $item, array $from, ?array $seen, array $changes): void
    {
        Tx::run(function () use ($item, $from, $seen, $changes) {
            $q = FollowupItem::where('id', $item->id)->whereIn('status', $from);
            if ($seen !== null) {
                // Re-checked at write time: the version the reviewer saw is still the latest one.
                $this->requireSeen($this->latest($item->imagingCase), $seen[0], $seen[1]);
                $q->where('report_version_id', $seen[0]);
            }
            if ($q->update($changes + ['updated_at' => now()]) !== 1) {
                throw new WorkflowException(__('This item changed meanwhile (for example the report was amended, or another reviewer acted). Reload and review it again.'));
            }
        });
    }

    /**
     * The report version the professional saw (id AND number, both from the page they acted on) must still be the
     * latest one. Otherwise another professional saved, signed or amended meanwhile: recoverable 409, nothing done.
     */
    private function requireSeen(?ReportVersion $latest, ?int $seenId, ?int $seenVersion): void
    {
        if ($latest?->id !== $seenId || $latest?->version !== $seenVersion) {
            throw WorkflowException::stale();
        }
    }

    /** An item action is bound to the version the item was drafted from, and that version must be the latest. */
    private function requireItemSeen(FollowupItem $item, int $seenId, int $seenVersion): void
    {
        if ($item->report_version_id !== $seenId) {
            throw WorkflowException::stale();
        }
        $this->requireSeen($this->latest($item->imagingCase), $seenId, $seenVersion);
    }

    /** Reports are released/reviewed only on a case still in a reporting state (re-read, not the request's copy). */
    private function requireReportable(ImagingCase $case): void
    {
        if (! in_array(ImagingCase::whereKey($case->id)->first()?->state, self::REPORT_STATES, true)) {
            throw WorkflowException::stale();
        }
    }

    /**
     * A repeated identical request (double click, retry): the latest version was created by this user directly on
     * top of the version they saw, with exactly the same content. Returning it is the idempotent answer.
     */
    private function isReplay(?ReportVersion $latest, User $user, ?int $seenId, ?int $seenVersion, array $same): bool
    {
        if (! $latest || $latest->author_id !== $user->id || $latest->supersedes_id !== $seenId || $latest->version !== ($seenVersion ?? 0) + 1) {
            return false;
        }
        foreach ($same as $k => $v) {
            if ($latest->{$k} !== $v) {
                return false;
            }
        }

        return true;
    }

    private function requireLatestVersion(FollowupItem $item): void
    {
        if ($item->report_version_id !== $this->latest($item->imagingCase)?->id) {
            throw new WorkflowException(__('The report was amended after this item was drafted: it cannot be approved or sent. Review the latest version.'));
        }
    }
}
