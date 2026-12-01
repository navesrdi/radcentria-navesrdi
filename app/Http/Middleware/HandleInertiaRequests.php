<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'locale' => \App\Support\Locale::current(),
            'tagline' => __((string) config('radcentria.tagline')),
            'banner' => __((string) config('radcentria.banner')),
            'demoMode' => (bool) config('radcentria.demo_mode'),
            'aftersignEnabled' => (bool) config('radcentria.aftersign.enabled'),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'sandboxCaseId' => fn () => \App\Domain\Demo\Sandbox::case($request)?->id,
            'demoGuide' => fn () => \App\Domain\Demo\DemoGuide::for($request),
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'title' => $request->user()->title,
                    'email' => $request->user()->email,
                    'email_verified_at' => $request->user()->email_verified_at,
                    'role' => $request->user()->role->value,
                    'roleLabel' => $request->user()->role->label(),
                    'locale' => $request->user()->locale,
                    'institution' => $request->user()->institution?->name,
                    'isDemo' => $request->user()->is_demo,
                ] : null,
            ],
        ]);
    }
}
