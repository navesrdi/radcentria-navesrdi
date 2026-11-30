<?php

namespace App\Models;

use App\Enums\WorkflowPreset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Institution extends Model
{
    protected $fillable = ['name', 'slug', 'country', 'preset', 'settings'];

    protected function casts(): array
    {
        return [
            'preset' => WorkflowPreset::class,
            'settings' => 'array',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
