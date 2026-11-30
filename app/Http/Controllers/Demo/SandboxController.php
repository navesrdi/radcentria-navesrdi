<?php

namespace App\Http\Controllers\Demo;

use App\Domain\Audit\AuditLogger;
use App\Domain\Demo\ScenarioFactory;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * "Start a fresh sandbox case": clones the hero scenario with a new synthetic patient so concurrent
 * judges don't collide. The visitor enters as that patient; staff links on the landing page open the same case.
 */
class SandboxController extends Controller
{
    public const MAX_SANDBOX_CASES = 300;

    public function store(Request $request, ScenarioFactory $factory): RedirectResponse
    {
        abort_unless(config('radcentria.demo_mode'), 404);
        $data = $request->validate(['institution_id' => ['required', 'integer', 'exists:institutions,id']]);

        if (ImagingCase::where('is_sandbox', true)->count() >= self::MAX_SANDBOX_CASES) {
            return back()->with('error', 'Sandbox limit reached. An admin can reset the demo.');
        }

        $institution = Institution::findOrFail($data['institution_id']);
        $n = strtoupper(Str::random(4));
        $female = random_int(0, 1) === 1;

        $user = new User([
            'name' => ($female ? 'Sandbox Patient F-' : 'Sandbox Patient M-').$n,
            'email' => 'sandbox-'.Str::lower(Str::random(12)).'@'.$institution->slug.'.demo.invalid',
            'password' => Str::random(40),
        ]);
        $user->role = Role::Patient;
        $user->institution_id = $institution->id;
        $user->is_demo = true;
        $user->email_verified_at = now();
        $user->save();

        $patient = $factory->createPatient($institution, $user->name, now()->subYears($female ? 56 : 64)->subDays(random_int(1, 300))->toDateString(), $female ? 'F' : 'M', $user);
        $case = $factory->createCase($institution, $patient, 'sandbox', sandbox: true);
        AuditLogger::record('demo.sandbox_created', $user, $case);

        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('sandbox_case_id', $case->id);
        $request->session()->put('sandbox_institution_id', $institution->id);

        return redirect()->route('patient.case', $case)->with('success', 'Fresh sandbox case created. You are the synthetic patient.');
    }
}
