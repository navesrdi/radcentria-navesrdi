<?php

namespace App\Http\Controllers;

use App\Domain\Demo\Sandbox;
use App\Enums\Role;
use App\Models\Institution;
use App\Support\Release;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LandingController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $demoMode = (bool) config('radcentria.demo_mode');

        $roleOrder = array_map(fn (Role $r) => $r->value, Role::cases());

        $institutions = $demoMode
            ? Institution::query()
                // Only the fixed, intended demo identities — never visitors' sandbox identities.
                ->with(['users' => fn ($q) => $q->where('is_demo', true)->whereNull('sandbox_key')->where('email', 'not like', 'sandbox-%')])
                // US-style (physician-first) on the left, Brazil-style (standing protocol) on the right.
                ->orderByRaw("CASE WHEN preset = 'physician_first' THEN 0 ELSE 1 END")->orderBy('id')
                ->get()
                ->map(fn (Institution $i) => [
                    'id' => $i->id,
                    'name' => $i->name,
                    'country' => $i->country,
                    'preset' => $i->preset->value,
                    'presetLabel' => $i->preset->label(),
                    'exampleLabel' => $i->preset->exampleLabel(),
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

        $sandboxCase = $demoMode ? Sandbox::case($request) : null;
        $sandbox = $sandboxCase ? [
            'caseId' => $sandboxCase->id,
            'reference' => $sandboxCase->reference,
            'institutionId' => $sandboxCase->institution_id,
            'institution' => $sandboxCase->institution->name,
            'users' => Sandbox::identities($request)->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'title' => $u->title,
                'role' => $u->role->value,
                'roleLabel' => $u->role->label(),
            ])->values(),
        ] : null;

        return Inertia::render('welcome', [
            'demoMode' => $demoMode,
            'institutions' => $institutions,
            'sandbox' => $sandbox,
            'release' => Release::info(),
            'repositoryUrl' => config('radcentria.repository_url'),
        ]);
    }
}
