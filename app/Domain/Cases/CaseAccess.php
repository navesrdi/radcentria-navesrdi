<?php

namespace App\Domain\Cases;

use App\Enums\Role;
use App\Models\ImagingCase;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tenant + sandbox + role + assignment scoping. Admins get no clinical record access.
 */
class CaseAccess
{
    private const SLOT = [
        'nurse' => 'assigned_nurse_id',
        'technologist' => 'assigned_technologist_id',
        'radiologist' => 'assigned_radiologist_id',
    ];

    public static function canView(User $user, ImagingCase $case): bool
    {
        // Quarantined legacy rows (sandbox cases created before per-visitor isolation) belong to nobody.
        if ($case->quarantined_at !== null) {
            return false;
        }
        if ($user->role === Role::Patient) {
            return $case->patient()->where('user_id', $user->id)->exists();
        }
        if ($user->role === Role::Admin || $user->institution_id === null) {
            return false;
        }
        if ($case->institution_id !== $user->institution_id) {
            return false;
        }
        // Sandbox isolation: staff see only cases of their own sandbox (or, for fixed demo staff, the shared seed).
        if ($case->sandbox_key !== $user->sandbox_key) {
            return false;
        }
        $slot = self::SLOT[$user->role->value];

        return $case->{$slot} === null || $case->{$slot} === $user->id;
    }

    public static function scopeVisible(Builder $query, User $user): Builder
    {
        $query->whereNull('quarantined_at');
        if ($user->role === Role::Patient) {
            return $query->whereHas('patient', fn ($q) => $q->where('user_id', $user->id));
        }
        if ($user->role === Role::Admin || $user->institution_id === null) {
            return $query->whereRaw('1 = 0');
        }
        $slot = self::SLOT[$user->role->value];

        return $query->where('institution_id', $user->institution_id)
            ->where(fn ($q) => $user->sandbox_key === null ? $q->whereNull('sandbox_key') : $q->where('sandbox_key', $user->sandbox_key))
            ->where(fn ($q) => $q->whereNull($slot)->orWhere($slot, $user->id));
    }
}
