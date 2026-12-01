<?php

namespace App\Models;

use App\Domain\Workflow\DecisionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Immutable simulated clinician decision. Only the stale flag may be set afterwards.
 */
class ClinicianDecision extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'decision' => DecisionType::class,
            'evidence_ids' => 'array',
            'reviewed_findings' => 'array',
            'is_stale' => 'boolean',
            'stale_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (ClinicianDecision $d) {
            $allowed = ['is_stale', 'stale_reason', 'stale_at'];
            if (array_diff(array_keys($d->getDirty()), $allowed) !== []) {
                throw new LogicException('Clinician decisions are immutable.');
            }
        });
        static::deleting(fn () => throw new LogicException('Clinician decisions are immutable.'));
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function protocol(): BelongsTo
    {
        return $this->belongsTo(Protocol::class);
    }

    public function escalation(): BelongsTo
    {
        return $this->belongsTo(Escalation::class);
    }
}
