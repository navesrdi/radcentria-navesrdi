<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Patient extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['birth_date' => 'date', 'is_synthetic' => 'boolean'];
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cases(): HasMany
    {
        return $this->hasMany(ImagingCase::class);
    }

    public function ageOn(?\DateTimeInterface $date = null): int
    {
        return (int) floor($this->birth_date->diffInYears($date ?? now(), true));
    }
}
