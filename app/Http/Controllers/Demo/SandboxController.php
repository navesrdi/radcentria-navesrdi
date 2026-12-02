<?php

namespace App\Http\Controllers\Demo;

use App\Domain\Audit\AuditLogger;
use App\Domain\Demo\Sandbox;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Orders\OrderScenarios;
use App\Domain\Orders\OrderService;
use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\WorkflowException;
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
        // Judge scenarios (all synthetic, all in a private sandbox): contrast safety (default), a routine journey, MRI
        // safety, an urgent handoff (patient already pressed "I have symptoms now"), Protocol Intelligence (an MRI order
        // linked to the case) and AfterSign (a closed case with a signed synthetic report).
        $data = $request->validate(['institution_id' => ['required', 'integer', 'exists:institutions,id'], 'scenario' => ['nullable', 'in:ct,mri,routine,urgent,protocol,aftersign']]);
        $scenario = $data['scenario'] ?? 'ct';
        $mri = in_array($scenario, ['mri', 'protocol'], true);

        if (ImagingCase::where('is_sandbox', true)->whereNull('quarantined_at')->count() >= self::MAX_SANDBOX_CASES) {
            return back()->with('error', __('Sandbox limit reached. Please use the shared demo identities, or ask the team to restore the demo.'));
        }

        $institution = Institution::findOrFail($data['institution_id']);
        $key = Str::random(40);

        [$patientUser, $case, $order, $rad] = DB::transaction(function () use ($institution, $key, $factory, $mri, $scenario) {
            $n = strtoupper(Str::random(4));
            $female = random_int(0, 1) === 1;

            $patientUser = $this->identity($institution, $key, Role::Patient, ($female ? 'Sandbox Patient F-' : 'Sandbox Patient M-').$n, null);
            // The sandbox team mirrors the institution's fixed demo team (same names/titles), but is private to this visitor.
            foreach (Sandbox::TEAM_ROLES as $role) {
                $template = $factory->staff($institution, $role);
                $this->identity($institution, $key, $role, $template?->name ?? $role->label(), trim(($template?->title ?? $role->label()).' · your sandbox'));
            }

            $patient = $factory->createPatient($institution, $patientUser->name, now()->subYears($female ? 56 : 64)->subDays(random_int(1, 300))->toDateString(), $female ? 'F' : 'M', $patientUser);
            $label = match ($scenario) {
                'mri' => 'sandbox_mri', 'routine' => 'sandbox_routine', 'urgent' => 'sandbox_urgent', 'protocol' => 'sandbox_protocol', 'aftersign' => 'sandbox_aftersign', default => 'sandbox',
            };
            $case = $mri
                ? $factory->createCase($institution, $patient, $label, sandbox: true, exam: 'MR-BRAIN-NC', sandboxKey: $key)
                : $factory->createCase($institution, $patient, $label, sandbox: true, sandboxKey: $key);
            AuditLogger::record('demo.sandbox_created', $patientUser, $case);
            $nurse = User::where('sandbox_key', $key)->where('role', 'nurse')->first();
            $rad = User::where('sandbox_key', $key)->where('role', 'radiologist')->first();

            // Every sandbox journey starts at "Exam requested": a synthetic requisition, interpreted and linked to the case.
            $orders = app(OrderService::class);
            $text = $scenario === 'protocol'
                ? OrderScenarios::ALL['A']['text']
                : $case->exam_name.'. '.trim(str_replace('Synthetic indication:', 'Indication:', (string) $case->clinical_indication)).' Requested by: Dr. Synthetic Requester (simulated).';
            $order = $orders->create($institution, $key, $nurse, $scenario === 'protocol' ? 'scenario' : 'text', $text, scenario: $scenario === 'protocol' ? 'A' : null);
            try {
                $orders->link($order, $nurse, $case, $order->version);
            } catch (WorkflowException) {
                // Not linkable (fields not documented): the order stays visible on its own page, never forced onto the case.
            }

            if ($scenario === 'urgent') {
                $case = $factory->submitIntake($case, ScenarioFactory::routineAnswers($patient->sex));
                app(UrgencyService::class)->raise($case, $patientUser, 'patient_button');
            }
            if ($scenario === 'aftersign') {
                $case = $factory->seedAfterSignExample($case);
            }

            return [$patientUser, $case, $order, $rad];
        });

        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }
        // Protocol Intelligence and AfterSign start with the radiologist; every other scenario starts with the patient.
        $startsWithRadiologist = in_array($scenario, ['protocol', 'aftersign'], true) && $rad;
        Auth::login($startsWithRadiologist ? $rad : $patientUser);
        $request->session()->regenerate();
        Sandbox::restore($request, ['sandbox_key' => $key, 'sandbox_case_id' => $case->id, 'sandbox_institution_id' => $institution->id]);

        if ($scenario === 'protocol') {
            return redirect()->route('orders.show', $order)->with('success', __('Protocol Intelligence scenario: you are the radiologist of your private sandbox. Review the extracted fields and the proposal.'));
        }
        if ($scenario === 'aftersign') {
            return redirect()->route('cases.show', $case)->with('success', __('AfterSign scenario: the synthetic report is signed. Review the drafted recommendation, approve and send it.'));
        }

        return redirect()->route('patient.case', $case)->with('success', $scenario === 'urgent'
            ? __('Urgent handoff scenario: as the patient you already sent an urgent alert from "Need help now?". Open the Judge Guide to continue as the nurse.')
            : __('Fresh sandbox case created. You are the synthetic patient; your private care team is on the home page and in the guide.'));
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
