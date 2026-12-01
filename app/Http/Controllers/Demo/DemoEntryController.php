<?php

namespace App\Http\Controllers\Demo;

use App\Domain\Cases\CaseAccess;
use App\Domain\Demo\DemoGuide;
use App\Domain\Demo\Sandbox;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\ImagingCase;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * One-click role entry: creates a real server-side session for a synthetic demo user.
 * Only when DEMO_MODE=true, only for users flagged is_demo, and a sandbox identity only from the
 * session that created its sandbox (same 404 as an unknown user, so identities can't be probed).
 */
class DemoEntryController extends Controller
{
    public function store(Request $request, User $user): RedirectResponse
    {
        abort_unless(config('radcentria.demo_mode'), 404);
        abort_unless($user->is_demo, 404);
        if ($user->sandbox_key !== null) {
            abort_unless(hash_equals($user->sandbox_key, (string) Sandbox::key($request)), 404);
        } else {
            abort_unless(User::isSharedSeed($user), 404); // R02: legacy identities are never public
        }

        $kept = Sandbox::capture($request);
        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }
        Auth::login($user);
        $request->session()->regenerate();
        Sandbox::restore($request, $kept);

        // Guided demo deep links: only whitelisted in-app paths.
        $redirect = (string) $request->input('redirect', '');
        if ($redirect !== '' && in_array($redirect, DemoGuide::ALLOWED_REDIRECTS, true)) {
            return redirect($redirect);
        }

        // Staff open the requested (or sandbox) case directly — only if they are authorized for it.
        $caseId = $request->integer('case_id') ?: ($kept['sandbox_case_id'] ?? null);
        if ($caseId && $user->role->isStaff() && $user->role !== Role::Admin) {
            $case = ImagingCase::find($caseId);
            if ($case && CaseAccess::canView($user, $case)) {
                return redirect()->route('cases.show', $case);
            }
        }

        return redirect()->route('dashboard');
    }
}
