<?php

namespace App\Domain\Demo;

use App\Enums\Role;
use App\Models\ImagingCase;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The visitor's sandbox lives in their session: an unguessable key, the sandbox case and its institution.
 * Sandbox identities (patient, nurse, technologist, radiologist) carry the same key and can only be entered
 * from the session that created them. Authorization never trusts the session alone: CaseAccess compares the
 * user's sandbox key with the case's.
 */
class Sandbox
{
    private const KEYS = ['sandbox_key', 'sandbox_case_id', 'sandbox_institution_id'];

    public const STAFF_ROLES = [Role::Nurse, Role::Technologist, Role::Radiologist];

    /** The private team also has an admin, whose workflow toggles apply to this sandbox only. */
    public const TEAM_ROLES = [Role::Nurse, Role::Technologist, Role::Radiologist, Role::Admin];

    public static function key(Request $request): ?string
    {
        $key = $request->session()->get('sandbox_key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /** The visitor's sandbox case, only if it really belongs to their sandbox key. */
    public static function case(Request $request): ?ImagingCase
    {
        $key = self::key($request);
        $id = $request->session()->get('sandbox_case_id');
        if (! $key || ! $id) {
            return null;
        }

        return ImagingCase::where('id', $id)->where('sandbox_key', $key)->first();
    }

    /** Sandbox identities for the visitor's key, ordered patient → nurse → technologist → radiologist. */
    public static function identities(Request $request): Collection
    {
        $key = self::key($request);
        if (! $key) {
            return collect();
        }
        $order = array_map(fn (Role $r) => $r->value, Role::cases());

        return User::where('sandbox_key', $key)->where('is_demo', true)->get()
            ->sortBy(fn (User $u) => array_search($u->role->value, $order, true))->values();
    }

    /** Session values to carry across a logout/login (session invalidation would otherwise drop them). */
    public static function capture(Request $request): array
    {
        return array_filter(array_map(fn ($k) => $request->session()->get($k), array_combine(self::KEYS, self::KEYS)), fn ($v) => $v !== null);
    }

    public static function restore(Request $request, array $values): void
    {
        foreach ($values as $k => $v) {
            if (in_array($k, self::KEYS, true)) {
                $request->session()->put($k, $v);
            }
        }
    }
}
