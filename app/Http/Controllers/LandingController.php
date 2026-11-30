<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Institution;
use Inertia\Inertia;
use Inertia\Response;

class LandingController extends Controller
{
    public function __invoke(): Response
    {
        $demoMode = (bool) config('radcentria.demo_mode');

        $roleOrder = array_map(fn (Role $r) => $r->value, Role::cases());

        $institutions = $demoMode
            ? Institution::query()
                ->with(['users' => fn ($q) => $q->where('is_demo', true)])
                ->orderBy('id')
                ->get()
                ->map(fn (Institution $i) => [
                    'id' => $i->id,
                    'name' => $i->name,
                    'country' => $i->country,
                    'preset' => $i->preset->value,
                    'presetLabel' => $i->preset->label(),
                    'presetSummary' => $i->preset->summary(),
                    'users' => $i->users
                        ->sortBy(fn ($u) => array_search($u->role->value, $roleOrder, true))
                        ->values()
                        ->map(fn ($u) => [
                            'id' => $u->id,
                            'name' => $u->name,
                            'title' => $u->title,
                            'role' => $u->role->value,
                            'roleLabel' => $u->role->label(),
                        ]),
                ])
            : [];

        return Inertia::render('welcome', [
            'demoMode' => $demoMode,
            'institutions' => $institutions,
            'repositoryUrl' => config('radcentria.repository_url'),
        ]);
    }
}
