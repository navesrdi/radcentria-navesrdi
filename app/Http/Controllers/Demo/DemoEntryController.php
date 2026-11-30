<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * One-click role entry: creates a real server-side session for a synthetic demo user.
 * Only available when DEMO_MODE=true and only for users flagged is_demo.
 */
class DemoEntryController extends Controller
{
    public function store(Request $request, User $user): RedirectResponse
    {
        abort_unless(config('radcentria.demo_mode'), 404);
        abort_unless($user->is_demo, 404);

        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }
}
