<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An explicit urgent alert for the care team. Open until authorized staff resolve it with a note.
 */
class UrgentAlert extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function imagingCase(): BelongsTo
    {
        return $this->belongsTo(ImagingCase::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(UrgentAlertEvent::class)->orderBy('id');
    }

    public function hasAssessment(): bool
    {
        return $this->events()->where('kind', 'assessment')->exists();
    }

    public function raiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            'patient_button' => __('Patient sent an urgent alert ("Need help now?")'),
            'chat_safety_rule' => __('Safety rule matched current symptoms in the patient chat (deterministic)'),
            'assistant' => __('Assistant flagged possible urgent symptoms'),
            default => __('Raised by staff'),
        };
    }
}
