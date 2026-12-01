<?php

namespace App\Http\Controllers\Demo;

use App\Domain\Cases\CaseAccess;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\ImagingCase;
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

        $keepSandbox = $request->session()->get('sandbox_case_id');
        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }
        if ($keepSandbox) {
            $request->session()->put('sandbox_case_id', $keepSandbox);
        }

        $sandboxCaseId = $request->session()->get('sandbox_case_id');

        Auth::login($user);
        $request->session()->regenerate();

        // Guided demo deep links: only whitelisted in-app paths.
        $redirect = (string) $request->input('redirect', '');
        if ($redirect !== '' && in_array($redirect, \App\Domain\Demo\DemoGuide::ALLOWED_REDIRECTS, true)) {
            if ($sandboxCaseId) {
                $request->session()->put('sandbox_case_id', $sandboxCaseId);
            }

            return redirect($redirect);
        }

        // Keep the visitor's sandbox case so staff roles can jump straight to it.
        $caseId = $request->integer('case_id') ?: $sandboxCaseId;
        if ($sandboxCaseId) {
            $request->session()->put('sandbox_case_id', $sandboxCaseId);
        }
        if ($caseId && $user->role->isStaff() && $user->role !== Role::Admin) {
            $case = ImagingCase::find($caseId);
            if ($case && CaseAccess::canView($user, $case)) {
                return redirect()->route('cases.show', $case);
            }
        }

        return redirect()->route('dashboard');
    }
}
