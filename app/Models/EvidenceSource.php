<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EvidenceSource extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['accessed_on' => 'date'];
    }
}
