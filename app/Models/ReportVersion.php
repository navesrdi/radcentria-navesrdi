<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * One version of a (synthetic) radiology report. Versions are append-only: a correction or amendment is a
 * new version; the body of an existing version never changes.
 */
class ReportVersion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'released_at' => 'datetime', 'created_at' => 'datetime', 'no_followup_confirmed_at' => 'datetime', 'version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (ReportVersion $r) {
            // Workflow markers of THIS version only (release, extraction, "no follow-up needed"); never the content.
            $allowed = ['released_at', 'released_by', 'extraction_status', 'extraction_origin', 'no_followup_confirmed_at', 'no_followup_confirmed_by'];
            if (array_diff(array_keys($r->getDirty()), $allowed) !== []) {
                throw new LogicException('Report versions are append-only.');
            }
        });
        static::deleting(fn () => throw new LogicException('Report versions are append-only.'));
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(FollowupItem::class);
    }

    public function isSigned(): bool
    {
        return in_array($this->status, ['final', 'amended'], true);
    }
}
