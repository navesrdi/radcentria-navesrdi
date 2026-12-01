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

    /** Age for display and rules with a full birth date (lower bound when the birth date is partial). */
    public function ageOn(?\DateTimeInterface $date = null): int
    {
        return $this->ageBounds($date)[0];
    }

    /**
     * [min, max] age in completed years. With a partial birth date (FHIR "YYYY" or "YYYY-MM") the exact day is
     * unknown, so the age is a range; birth_date then holds only the earliest possible day as an internal anchor.
     *
     * @return array{0: int, 1: int}
     */
    public function ageBounds(?\DateTimeInterface $date = null): array
    {
        $at = \Carbon\CarbonImmutable::instance($date ?? now());
        $start = \Carbon\CarbonImmutable::parse($this->birth_date->toDateString());
        $latest = match ($this->birth_date_precision ?? 'day') {
            'year' => $start->endOfYear()->startOfDay(),
            'month' => $start->endOfMonth()->startOfDay(),
            default => $start,
        };
        $years = fn ($from) => (int) floor($from->diffInYears($at, true));

        return [$years($latest), $years($start)];
    }

    /** Birth date as recorded, never padded into an invented full date. */
    public function birthDateLabel(): string
    {
        return match ($this->birth_date_precision ?? 'day') {
            'year', 'month' => (string) ($this->birth_date_raw ?: $this->birth_date->format($this->birth_date_precision === 'year' ? 'Y' : 'Y-m')),
            default => $this->birth_date->toDateString(),
        };
    }

    public function ageLabel(): string
    {
        [$min, $max] = $this->ageBounds();

        return $min === $max ? "{$min} y" : "{$min}–{$max} y (birth date: {$this->birthDateLabel()})";
    }
}
