<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImagingOrder extends Model
{
    protected $guarded = ['id'];

    /** Conceptual lifecycle. Only "protocol_confirmed" / "scheduled" orders are active; the rest never authorize anything. */
    public const STATUSES = ['received', 'interpretation_pending', 'needs_info', 'review_required', 'protocol_suggested', 'protocol_confirmed', 'scheduled', 'cancelled', 'suspended', 'not_actionable'];

    protected function casts(): array
    {
        return ['raw_resource' => 'array', 'fields' => 'array', 'proposal' => 'array', 'history' => 'array', 'version' => 'integer', 'case_review_required' => 'boolean',
            'reconciled_signature' => 'array', 'reconciled_version' => 'integer', 'reconciled_at' => 'datetime', 'linked_at' => 'datetime', 'material_changed_at' => 'datetime'];
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    /** Has the clinically relevant content changed since it was last reconciled with the linked case? */
    public function driftedSinceReconciliation(): bool
    {
        if ($this->reconciled_signature === null) {
            return (bool) $this->case_review_required; // legacy link without a stored reconciliation
        }

        return self::relevantSignature($this->fields) != $this->reconciled_signature;
    }

    /** The clinically relevant part of the interpretation: a change here after linking needs a radiologist review. */
    public static function relevantSignature(?array $fields): array
    {
        return collect(['modality', 'body_region', 'laterality', 'contrast_requested'])
            ->mapWithKeys(fn ($k) => [$k => $fields[$k]['value'] ?? (($fields[$k]['state'] ?? null) === 'conflicting' ? 'conflicting' : null)])->all();
    }
}
