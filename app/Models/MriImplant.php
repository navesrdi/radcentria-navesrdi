<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MriImplant extends Model
{
    protected $guarded = ['id'];

    public const STATUSES = ['MR_SAFE', 'MR_CONDITIONAL', 'MR_UNSAFE', 'UNVERIFIED'];

    public const CATEGORIES = ['cardiac_device', 'neurostimulator', 'cochlear_implant', 'aneurysm_clip', 'stent', 'heart_valve', 'orthopedic', 'infusion_pump', 'foreign_body', 'other', 'unknown'];

    public const MATCH_TYPES = ['exact', 'generic', 'none'];

    protected function casts(): array
    {
        return [
            'documentation' => 'array',
            'conflict' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** Identified to the exact make and model (a generic description is never enough). */
    public function isIdentified(): bool
    {
        return $this->match_type === 'exact' && trim((string) $this->manufacturer) !== '' && trim((string) $this->model) !== '';
    }

    public function hasDocumentation(): bool
    {
        return collect($this->documentation ?? [])->contains(fn ($d) => trim((string) ($d['title'] ?? '')) !== '');
    }
}
