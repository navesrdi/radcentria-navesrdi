<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An actionable recommendation from a signed report and its closed-loop communication task.
 * Drafted (by AI, rules or a clinician) → approved by a clinician → communicated (demo inbox / patient portal)
 * → acknowledged → follow-up pending → resolved. Generated, sent, acknowledged and resolved are distinct events.
 */
class FollowupItem extends Model
{
    public const STATUSES = [
        'AWAITING_REVIEW' => 'Draft — awaiting clinical review',
        'APPROVED' => 'Approved — not yet communicated',
        'COMMUNICATED' => 'Communicated — awaiting acknowledgment',
        'ACKNOWLEDGED' => 'Acknowledged',
        'FOLLOW_UP_PENDING' => 'Follow-up pending',
        'RESOLVED' => 'Resolved',
        'REJECTED' => 'Rejected by clinician',
        'SUPERSEDED' => 'Superseded by a report amendment',
    ];

    public const KINDS = [
        'follow_up_imaging' => 'Follow-up imaging',
        'clinical_evaluation' => 'Additional clinical evaluation',
        'actionable_finding' => 'Actionable finding',
        'amendment' => 'Report amendment',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'due_date' => 'date', 'approved_at' => 'datetime', 'communicated_at' => 'datetime', 'physician_ack_at' => 'datetime',
            'patient_ack_at' => 'datetime', 'resolved_at' => 'datetime', 'amendment_flag' => 'boolean',
        ];
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    public function reportVersion(): BelongsTo
    {
        return $this->belongsTo(ReportVersion::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function includesPhysician(): bool
    {
        return in_array($this->recipient, ['referring_physician', 'both'], true);
    }

    public function includesPatient(): bool
    {
        return in_array($this->recipient, ['patient', 'both'], true);
    }

    public function isOverdue(): bool
    {
        return $this->due_date !== null && $this->due_date->isPast() && ! in_array($this->status, ['RESOLVED', 'REJECTED', 'SUPERSEDED'], true);
    }
}
