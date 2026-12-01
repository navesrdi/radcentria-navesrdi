<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Workflow toggles private to one visitor sandbox. Overrides the institution settings only for that sandbox's cases. */
class SandboxSetting extends Model
{
    protected $fillable = ['sandbox_key', 'institution_id', 'settings'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
