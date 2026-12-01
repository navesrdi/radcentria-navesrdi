<?php

namespace App\Http\Controllers\Demo;

use App\Domain\Audit\AuditLogger;
use App\Domain\Demo\Sandbox;
use App\Domain\Demo\ScenarioFactory;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Start a fresh sandbox case": clones the hero scenario with a new synthetic patient AND a private synthetic
 * care team (nurse, technologist, radiologist), all tagged with an unguessable sandbox key kept in the visitor's
 * session. Other visitors cannot see the case, enter these identities or reach them by URL.
 */
class SandboxController extends Controller
{
    public const MAX_SANDBOX_CASES = 300;

    public function store(Request $request, ScenarioFactory $factory): RedirectResponse
    {
        abort_unless(config('radcentria.demo_mode'), 404);
        $data = $request->validate(['institution_id' => ['required', 'integer', 'exists:institutions,id'], 'scenario' => ['nullable', 'in:ct,mri']]);
        $mri = ($data['scenario'] ?? 'ct') === 'mri';

        if (ImagingCase::where('is_sandbox', true)->whereNull('quarantined_at')->count() >= self::MAX_SANDBOX_CASES) {
            return back()->with('error', __('Sandbox limit reached. Please use the shared demo identities, or ask the team to restore the demo.'));
        }

        $institution = Institution::findOrFail($data['institution_id']);
        $key = Str::random(40);

        [$patientUser, $case] = DB::transaction(function () use ($institution, $key, $factory, $mri) {
            $n = strtoupper(Str::random(4));
            $female = random_int(0, 1) === 1;

            $patientUser = $this->identity($institution, $key, Role::Patient, ($female ? 'Sandbox Patient F-' : 'Sandbox Patient M-').$n, null);
            // The sandbox team mirrors the institution's fixed demo team (same names/titles), but is private to this visitor.
            foreach (Sandbox::TEAM_ROLES as $role) {
                $template = $factory->staff($institution, $role);
                $this->identity($institution, $key, $role, $template?->name ?? $role->label(), trim(($template?->title ?? $role->label()).' · your sandbox'));
            }

            $patient = $factory->createPatient($institution, $patientUser->name, now()->subYears($female ? 56 : 64)->subDays(random_int(1, 300))->toDateString(), $female ? 'F' : 'M', $patientUser);
            $case = $mri
                ? $factory->createCase($institution, $patient, 'sandbox_mri', sandbox: true, exam: 'MR-BRAIN-NC', sandboxKey: $key)
                : $factory->createCase($institution, $patient, 'sandbox', sandbox: true, sandboxKey: $key);
            AuditLogger::record('demo.sandbox_created', $patientUser, $case);

            return [$patientUser, $case];
        });

        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }
        Auth::login($patientUser);
        $request->session()->regenerate();
        Sandbox::restore($request, ['sandbox_key' => $key, 'sandbox_case_id' => $case->id, 'sandbox_institution_id' => $institution->id]);

        return redirect()->route('patient.case', $case)->with('success', __('Fresh sandbox case created. You are the synthetic patient; your private care team is on the home page and in the guide.'));
    }

    private function identity(Institution $institution, string $key, Role $role, string $name, ?string $title): User
    {
        $user = new User([
            'name' => $name,
            'title' => $title,
            'email' => 'sandbox-'.$role->value.'-'.Str::lower(Str::random(12)).'@'.$institution->slug.'.demo.invalid',
            'password' => Str::random(40),
        ]);
        $user->role = $role;
        $user->institution_id = $institution->id;
        $user->is_demo = true;
        $user->sandbox_key = $key;
        $user->email_verified_at = now();
        $user->save();

        return $user;
    }
}
