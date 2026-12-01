<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImagingOrder extends Model
{
    protected $guarded = ['id'];

    /** Conceptual lifecycle. Only "protocol_confirmed" / "scheduled" orders are active; the rest never authorize anything. */
    public const STATUSES = ['received', 'interpretation_pending', 'needs_info', 'review_required', 'protocol_suggested', 'protocol_confirmed', 'scheduled', 'cancelled', 'suspended'];

    protected function casts(): array
    {
        return ['raw_resource' => 'array', 'fields' => 'array', 'proposal' => 'array', 'history' => 'array', 'version' => 'integer'];
    }
}
