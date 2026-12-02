<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImagingOrder extends Model
{
    protected $guarded = ['id'];

    /** Conceptual lifecycle. Only "protocol_confirmed" / "scheduled" orders are active; the rest never authorize anything. */
    public const STATUSES = ['received', 'interpretation_pending', 'needs_info', 'review_required', 'protocol_suggested', 'protocol_confirmed', 'scheduled', 'cancelled', 'suspended'];

    protected function casts(): array
    {
        return ['raw_resource' => 'array', 'fields' => 'array', 'proposal' => 'array', 'history' => 'array', 'version' => 'integer', 'case_review_required' => 'boolean'];
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    /** The clinically relevant part of the interpretation: a change here after linking needs a radiologist review. */
    public static function relevantSignature(?array $fields): array
    {
        return collect(['modality', 'body_region', 'laterality', 'contrast_requested'])
            ->mapWithKeys(fn ($k) => [$k => $fields[$k]['value'] ?? null])->all();
    }
}
