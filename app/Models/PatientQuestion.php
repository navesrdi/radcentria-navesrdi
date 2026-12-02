<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientQuestion extends Model
{
    protected $guarded = ['id'];

    public const AUDIENCES = ['nurse', 'technologist', 'radiologist'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'clarified_at' => 'datetime'];
    }

    public function answerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    /** Presentation shared by the patient and staff views (never other patients' data). */
    public function present(): array
    {
        return [
            'id' => $this->id, 'audience' => $this->audience, 'body' => $this->body, 'status' => $this->status,
            'answer' => $this->answer, 'answeredBy' => $this->answerer?->name, 'answeredRole' => $this->answerer?->role?->label(),
            'answeredAt' => $this->answered_at?->toIso8601String(), 'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
