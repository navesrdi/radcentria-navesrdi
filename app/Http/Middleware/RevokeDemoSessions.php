<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sprint 5 (P0 2.2): turning DEMO_MODE off revokes every demo session already issued. Synthetic identities
 * (is_demo) are checked on every request, so a session created while the demo was on cannot keep working, and the
 * shared demo identities never gain privileges because the mode changed (see AdminController::readOnly()).
 */
class RevokeDemoSessions
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->is_demo && ! config('radcentria.demo_mode')) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            if ($request->expectsJson()) {
                return response()->json(['message' => __('The public demo is closed. Demo sessions have ended.')], 401);
            }

            return redirect('/')->with('error', __('The public demo is closed. Demo sessions have ended.'));
        }

        return $next($request);
    }
}
