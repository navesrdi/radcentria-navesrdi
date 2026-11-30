<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Protocol extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_synthetic' => 'boolean', 'standing_eligible' => 'boolean'];
    }

    public function institution(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'APPROVED';
    }
}
