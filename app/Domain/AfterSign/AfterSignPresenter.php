<?php

namespace App\Domain\AfterSign;

use App\Domain\Cases\CaseAccess;
use App\Enums\Role;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\ReportVersion;
use App\Models\User;

/** View models for AfterSign. Patients only ever see released reports and clinician-approved, communicated messages. */
class AfterSignPresenter
{
    public function forCase(ImagingCase $case, User $user): ?array
    {
        if (! AfterSignService::enabled()) {
            return null;
        }
        $versions = ReportVersion::with('author')->where('imaging_case_id', $case->id)->orderBy('version')->get();
        $latest = $versions->last();
        $previousSigned = $versions->filter(fn ($v) => $v->isSigned() && $v->id !== $latest?->id)->last();
        $items = FollowupItem::with('reportVersion')->where('imaging_case_id', $case->id)->orderBy('id')->get();

        return [
            'available' => in_array($case->state, AfterSignService::REPORT_STATES, true),
            'canEdit' => $user->role === Role::Radiologist,
            'canAcknowledge' => in_array($user->role, [Role::Radiologist, Role::Nurse], true),
            'reportStatus' => $latest?->status ?? 'pending',
            'reports' => $versions->map(fn ($v) => [
                'id' => $v->id, 'version' => $v->version, 'status' => $v->status, 'body' => $v->body, 'author' => $v->author?->name,
                'signedAt' => $v->signed_at?->toIso8601String(), 'createdAt' => $v->created_at?->toIso8601String(),
                'releasedAt' => $v->released_at?->toIso8601String(), 'amendmentReason' => $v->amendment_reason,
                'extractionStatus' => $v->extraction_status, 'extractionOrigin' => $v->extraction_origin,
                'noFollowupConfirmedAt' => $v->no_followup_confirmed_at?->toIso8601String(),
            ])->values(),
            // Per version, by identity: a newer version (addendum/amendment) starts unconfirmed.
            'noFollowupConfirmed' => $latest !== null && $latest->isSigned() && $latest->no_followup_confirmed_at !== null,
            'diff' => $latest && $previousSigned && $latest->status === 'amended' ? self::diff($previousSigned->body, $latest->body) + ['from' => $previousSigned->version, 'to' => $latest->version] : null,
            'items' => $items->map(fn ($i) => $this->item($i, $latest))->values(),
            'templates' => ['report' => SyntheticReports::CT_AP_FOLLOWUP, 'amendment' => SyntheticReports::CT_AP_AMENDMENT],
            'kinds' => array_map(fn ($l) => __($l), FollowupItem::KINDS),
        ];
    }

    public function item(FollowupItem $i, ?ReportVersion $latest = null): array
    {
        return [
            'id' => $i->id, 'kind' => $i->kind, 'kindLabel' => __(FollowupItem::KINDS[$i->kind] ?? $i->kind),
            'excerpt' => $i->excerpt, 'recommendation' => $i->recommendation, 'patientMessage' => $i->patient_message,
            'recipient' => $i->recipient, 'dueInterval' => $i->due_interval, 'dueDate' => $i->due_date?->toDateString(),
            'suggestedDueDate' => AfterSignService::suggestDueDate($i->due_interval, $i->reportVersion?->signed_at),
            'responsibleRole' => $i->responsible_role, 'origin' => $i->origin, 'aiStatus' => $i->ai_status,
            'status' => $i->status, 'statusLabel' => __(FollowupItem::STATUSES[$i->status] ?? $i->status),
            'reportVersion' => $i->reportVersion?->version, 'reportVersionId' => $i->report_version_id, 'isLatestVersion' => $latest ? $i->report_version_id === $latest->id : true,
            'approvedAt' => $i->approved_at?->toIso8601String(), 'communicatedAt' => $i->communicated_at?->toIso8601String(),
            'physicianAckAt' => $i->physician_ack_at?->toIso8601String(), 'patientAckAt' => $i->patient_ack_at?->toIso8601String(),
            'resolvedAt' => $i->resolved_at?->toIso8601String(), 'resolution' => $i->resolution, 'reviewNote' => $i->review_note,
            'amendmentFlag' => $i->amendment_flag, 'overdue' => $i->isOverdue(),
        ];
    }

    /** Patient portal: report status, the report text only if released, and only communicated, approved messages. */
    public function forPatient(ImagingCase $case): ?array
    {
        if (! AfterSignService::enabled()) {
            return null;
        }
        $latest = ReportVersion::where('imaging_case_id', $case->id)->orderByDesc('version')->first();
        $released = ReportVersion::where('imaging_case_id', $case->id)->whereNotNull('released_at')->orderByDesc('version')->first();
        $items = FollowupItem::where('imaging_case_id', $case->id)
            ->whereIn('recipient', ['patient', 'both'])
            ->whereIn('status', ['COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING', 'RESOLVED'])
            ->whereNotNull('patient_message')->orderBy('id')->get();

        return [
            'reportStatus' => match (true) {
                ! $latest => 'pending',
                $latest->status === 'preliminary' => 'in_progress',
                default => $released ? 'available' : 'signed_not_released',
            },
            'report' => $released ? ['version' => $released->version, 'status' => $released->status, 'body' => $released->body, 'releasedAt' => $released->released_at?->toIso8601String(),
                'newerVersionPending' => $latest && $latest->id !== $released->id] : null,
            'nextSteps' => $items->map(fn ($i) => [
                'id' => $i->id, 'kindLabel' => __(FollowupItem::KINDS[$i->kind] ?? $i->kind), 'message' => $i->patient_message,
                'communicatedAt' => $i->communicated_at?->toIso8601String(), 'acknowledgedAt' => $i->patient_ack_at?->toIso8601String(),
                'dueDate' => $i->due_date?->toDateString(), 'resolved' => $i->status === 'RESOLVED', 'amended' => $i->amendment_flag,
            ])->values(),
        ];
    }

    /** Radiologist / nurse dashboard, scoped to the cases this user may see (tenant, sandbox, role, assignment). */
    public function dashboard(User $user): array
    {
        $caseIds = CaseAccess::scopeVisible(ImagingCase::query(), $user)->pluck('id');
        $items = FollowupItem::with('reportVersion', 'imagingCase.patient')->whereIn('imaging_case_id', $caseIds)->orderBy('id')->get();
        // Current version per case (highest number), so items of an amended/superseded version are never shown as current.
        $latestByCase = ReportVersion::whereIn('imaging_case_id', $items->pluck('imaging_case_id')->unique())->orderBy('version')->get()->keyBy('imaging_case_id');
        $row = fn (FollowupItem $i) => $this->item($i, $latestByCase->get($i->imaging_case_id)) + ['caseId' => $i->imaging_case_id, 'caseReference' => $i->imagingCase->reference, 'patient' => $i->imagingCase->patient->name];
        $awaitingReport = ImagingCase::with('patient')->whereIn('id', $caseIds)->whereIn('state', array_map(fn ($s) => $s->value, AfterSignService::REPORT_STATES))
            ->get()->filter(function (ImagingCase $c) {
                $latest = ReportVersion::where('imaging_case_id', $c->id)->orderByDesc('version')->first();

                return ! $latest || ! $latest->isSigned();
            })->map(fn ($c) => ['caseId' => $c->id, 'caseReference' => $c->reference, 'patient' => $c->patient->name])->values();

        return [
            'reportsPending' => $awaitingReport,
            'awaitingApproval' => $items->where('status', 'AWAITING_REVIEW')->map($row)->values(),
            'readyToSend' => $items->where('status', 'APPROVED')->map($row)->values(),
            'awaitingAck' => $items->where('status', 'COMMUNICATED')->map($row)->values(),
            'followUpPending' => $items->whereIn('status', ['ACKNOWLEDGED', 'FOLLOW_UP_PENDING'])->map($row)->values(),
            'overdue' => $items->filter->isOverdue()->map($row)->values(),
            'amendmentFlags' => $items->where('amendment_flag', true)->whereNotIn('status', ['RESOLVED'])->map($row)->values(),
            // Labeled demo inbox: what a referring physician would receive (simulated, in-platform only).
            'demoInbox' => $items->filter(fn ($i) => $i->includesPhysician() && in_array($i->status, ['COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING', 'RESOLVED'], true))->map($row)->values(),
            'canAcknowledge' => in_array($user->role, [Role::Radiologist, Role::Nurse], true),
        ];
    }

    /** @return array{added: list<string>, removed: list<string>} sentence-level comparison */
    public static function diff(string $old, string $new): array
    {
        $split = fn (string $t) => array_values(array_filter(array_map(fn ($s) => trim(preg_replace('/\s+/u', ' ', $s)), preg_split('/(?<=[.!?])\s+|\n+/u', $t) ?: [])));
        $a = $split($old);
        $b = $split($new);

        return ['added' => array_values(array_diff($b, $a)), 'removed' => array_values(array_diff($a, $b))];
    }
}
