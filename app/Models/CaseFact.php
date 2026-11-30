<?php

namespace App\Models;

use App\Domain\Cases\FactSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only fact with provenance. Corrections create a new fact that supersedes the old one;
 * the original value is never erased.
 */
class CaseFact extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'source_type' => FactSource::class,
            'observed_on' => 'date',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (CaseFact $fact) {
            // Only a draft proposal may be promoted (draft -> active / rejected); values never change.
            $dirty = array_keys($fact->getDirty());
            if ($dirty !== ['status'] || $fact->getOriginal('status') !== 'draft' || ! in_array($fact->status, ['accepted', 'rejected'], true)) {
                throw new LogicException('Case facts are append-only.');
            }
        });
        static::deleting(fn () => throw new LogicException('Case facts are append-only.'));
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(CaseFact::class, 'supersedes_id');
    }
}
