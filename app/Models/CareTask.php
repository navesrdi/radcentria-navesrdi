<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Post-exam task (Sprint 5, 3.5): e.g. symptoms reported after the case was closed. It never reopens or edits the
 * closed case; it has an owner role, a visible queue, a status and a mandatory human resolution.
 */
class CareTask extends Model
{
    protected $guarded = ['id'];

    public const RESOLVER_ROLES = ['nurse', 'radiologist'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function kindLabel(): string
    {
        return match ($this->kind) {
            'post_exam_symptoms' => __('Symptoms reported after the exam'),
            default => __('Care task'),
        };
    }
}
