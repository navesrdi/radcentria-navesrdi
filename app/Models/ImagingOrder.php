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
            'reconciled_signature' => 'array', 'reconciled_version' => 'integer', 'material_revision' => 'integer', 'reconciled_revision' => 'integer', 'material_case_version' => 'integer', 'reconciled_at' => 'datetime', 'linked_at' => 'datetime', 'material_changed_at' => 'datetime'];
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    /** Has the clinically relevant content changed since it was last reconciled with the linked case? */
    public function driftedSinceReconciliation(): bool
    {
        // Monotonic revisions first: a change that later returns to the previous value stays unreconciled.
        if ((int) $this->material_revision > (int) $this->reconciled_revision) {
            return true;
        }
        if ($this->reconciled_signature === null) {
            return (bool) $this->case_review_required; // legacy link without a stored reconciliation
        }
        // Content check as a second line (keys absent from an older reconciliation are not compared).
        $current = self::relevantSignature($this->fields);
        foreach ((array) $this->reconciled_signature as $k => $v) {
            if (($current[$k] ?? null) !== $v) {
                return true;
            }
        }

        return false;
    }

    /** The clinically relevant part of the interpretation: a change here after linking needs a radiologist review. */
    public static function relevantSignature(?array $fields): array
    {
        $sig = collect(['modality', 'body_region', 'laterality', 'contrast_requested'])
            ->mapWithKeys(fn ($k) => [$k => $fields[$k]['value'] ?? (($fields[$k]['state'] ?? null) === 'conflicting' ? 'conflicting' : null)])->all();
        // The clinical indication is material too (normalized: case and spacing do not count as a change).
        $sig['indication'] = isset($fields['indication']['value']) ? mb_strtolower(trim(preg_replace('/'.chr(92).'s+/u', ' ', (string) $fields['indication']['value']))) : null;

        return $sig;
    }
}
