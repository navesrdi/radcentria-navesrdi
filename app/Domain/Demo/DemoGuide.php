<?php

namespace App\Domain\Demo;

use App\Domain\AfterSign\AfterSignService;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\FollowupItem;
use App\Models\Institution;
use App\Models\ReportVersion;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Guided demo panel for judges (P1): a step list with one-click deep links that follows the visitor's
 * own sandbox case through the workflow. Only in DEMO_MODE; synthetic users only.
 */
class DemoGuide
{
    public const ALLOWED_REDIRECTS = ['/passport/scan', '/fhir', '/admin', '/worklist', '/evidence', '/protocols', '/aftersign', '/orders'];

    public static function for(Request $request): ?array
    {
        if (! config('radcentria.demo_mode')) {
            return null;
        }
        $case = Sandbox::case($request);
        $institution = $case?->institution ?? Institution::orderByRaw("CASE WHEN preset = 'physician_first' THEN 0 ELSE 1 END")->orderBy('id')->first();
        if (! $institution) {
            return null;
        }
        $other = Institution::where('id', '!=', $institution->id)->orderBy('id')->first();

        // Clinical steps use the visitor's private sandbox team; the admin extra uses the fixed institution admin.
        $staff = User::where('institution_id', $institution->id)->where('is_demo', true)
            ->whereIn('role', ['nurse', 'technologist', 'radiologist'])
            ->when($case, fn ($q) => $q->where('sandbox_key', $case->sandbox_key), fn ($q) => $q->whereNull('sandbox_key'))
            ->orderBy('id')->get()->unique(fn ($u) => $u->role->value)->keyBy(fn ($u) => $u->role->value);
        // Admin extra: the visitor's own sandbox admin (private toggles) when they have a sandbox, else the read-only shared admin.
        $admin = User::where('institution_id', $institution->id)->where('is_demo', true)->where('role', 'admin')
            ->when($case, fn ($q) => $q->where('sandbox_key', $case->sandbox_key), fn ($q) => $q->whereNull('sandbox_key'))
            ->orderBy('id')->first();
        if ($admin) {
            $staff['admin'] = $admin;
        }
        $patientId = $case?->patient?->user_id;

        $s = $case?->state;
        $physicianFirst = $institution->preset === WorkflowPreset::PhysicianFirst;
        $past = fn (CaseState ...$states) => $s && ! in_array($s, [CaseState::Draft, ...$states], true);
        $reached = fn (CaseState ...$states) => $s && in_array($s, $states, true);
        $late = [CaseState::DecisionRecorded, CaseState::ReadyForAcquisition, CaseState::AcquisitionComplete, CaseState::Complete];

        $go = fn (?string $role, ?string $path = null) => [
            'role' => $role,
            'roleLabel' => $role ? Role::from($role)->label() : null,
            'userId' => $role === 'patient' ? $patientId : ($role ? $staff[$role]?->id ?? null : null),
            'path' => $path,
        ];

        $steps = [
            ['key' => 'sandbox', 'title' => __('Start a fresh sandbox case'), 'detail' => __('You become a synthetic patient with your own case — concurrent judges don\'t collide.'), 'done' => (bool) $case] + $go(null, '/'),
            ['key' => 'patient', 'title' => __('Patient: pre-screening by chat or checklist, then submit'), 'detail' => $case?->scenario === 'sandbox_routine'
                ? __('Routine journey: answer "No" to each question (no exceptions). A passport QR appears after you submit.')
                : __('Mention a prior reaction (e.g. "I had hives after CT dye"). Confirm what the assistant noted. A passport QR appears.'), 'done' => $past()] + $go('patient'),
            ['key' => 'nurse', 'title' => __('Nurse: import the Imaging Passport and validate facts'), 'detail' => __('Press "Import patient\'s Imaging Passport" (no camera or code needed in the guided demo; scanning still works). Confirm each answer (originals preserved), add a creatinine, complete the review.'), 'done' => $past(CaseState::IntakeSubmitted, CaseState::NursingReview)] + $go('nurse', '/passport/scan'),
        ];
        if ($physicianFirst) {
            $steps[] = ['key' => 'rad-assign', 'title' => __('Radiologist: record an explicit decision (approve or modify) with a rationale'), 'detail' => __('Physician-first: the radiologist protocols first. With screening flags, a routine assignment is blocked: only an explicit, documented decision resolves the exception.'), 'done' => $reached(CaseState::ProtocolAssigned, ...$late)] + $go('radiologist');
            $steps[] = ['key' => 'tech-close', 'title' => __('Technologist: acknowledge the decision, simulated acquisition, close'), 'detail' => __('The central safety guard re-checks urgency, exceptions and protocol compatibility at every step.'), 'done' => $reached(CaseState::Complete)] + $go('technologist');
        } else {
            $steps[] = ['key' => 'tech-escalate', 'title' => __('Technologist: select protocol → blocked → assistant drafts escalation'), 'detail' => __('Open "Why this guidance?" for the sources and "Technical audit" for the tool steps. Ask "What kVp should I use?" to see the assistant abstain. A human sends the escalation.'), 'done' => $reached(CaseState::Escalated, CaseState::Hold, CaseState::InformationRequired, ...$late)] + $go('technologist');
            $steps[] = ['key' => 'rad-decide', 'title' => __('Radiologist: review changes and sources, record a decision'), 'detail' => __('Simulated decision with rationale — the AI never decides.'), 'done' => $reached(...$late)] + $go('radiologist');
            $steps[] = ['key' => 'tech-close', 'title' => __('Technologist: decision returned → acquire → close'), 'detail' => __('The loop closes; the timeline shows the full audit trail.'), 'done' => $reached(CaseState::Complete)] + $go('technologist');
        }

        // The same case continues to the report and the follow-up loop (AfterSign), so the journey ends where care continues.
        if (AfterSignService::enabled()) {
            $signed = $case && ReportVersion::where('imaging_case_id', $case->id)->whereIn('status', ['final', 'amended'])->exists();
            $communicated = $case && FollowupItem::where('imaging_case_id', $case->id)
                ->whereIn('status', ['COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING', 'RESOLVED'])->exists();
            $steps[] = ['key' => 'report', 'title' => __('Radiologist: sign the report; Marie drafts the follow-up'), 'detail' => __('On your case: Insert synthetic demo report → Sign final report. Recommendations are drafted only from explicit report text, quoted verbatim.'), 'done' => $signed] + $go('radiologist');
            $steps[] = ['key' => 'followup', 'title' => __('AfterSign: approve, send and acknowledge the follow-up'), 'detail' => __('Review & approve → Send → acknowledge in the labeled demo inbox (simulated referring physician). Nothing leaves the platform.'), 'done' => $communicated] + $go('radiologist', '/aftersign');
        }

        $current = null;
        foreach ($steps as $i => $st) {
            if (! $st['done']) {
                $current = $i;
                break;
            }
        }

        $extras = array_values(array_filter([
            AfterSignService::enabled()
                ? ['key' => 'aftersign', 'title' => __('AfterSign shortcut: pre-loaded example case'), 'detail' => __('Seeded before your visit (already signed): approve the drafted recommendation, send it, acknowledge it in the demo inbox.')] + $go('radiologist', '/aftersign')
                : null,
        ]));
        $extras = [...$extras, ...[
            ['key' => 'orders', 'title' => __('Protocol Intelligence: interpret an MRI order'), 'detail' => __('Radiologist → Imaging orders → scenario A (suspected encephalitis): extracted fields, proposal, adaptations to accept one by one.')] + $go('radiologist', '/orders'),
            ['key' => 'fhir', 'title' => __('SIIM FHIR import (Live/Offline badge)'), 'detail' => __('Nurse → Import from SIIM FHIR.')] + $go('nurse', '/fhir'),
            ['key' => 'admin', 'title' => __('Admin: workflow toggles and audit log'), 'detail' => $case ? __('Your sandbox admin: toggles apply only to your sandbox; safety gates stay on.') : __('Read-only shared admin. Start a sandbox to try the toggles privately.')] + $go('admin', '/admin'),
            ['key' => 'rules', 'title' => __('Evidence & deterministic rules'), 'detail' => __('DRAFT rule set and curated sources.')] + $go('radiologist', '/evidence'),
        ]];

        // An open urgent alert comes before every routine step: the guide says who acts now (institution policy decides
        // whether nursing may resolve or a physician must). It never resolves anything itself.
        $alert = null;
        $open = $case ? $case->urgentAlerts()->where('status', 'OPEN')->latest('id')->first() : null;
        if ($open) {
            $physicianOnly = WorkflowPolicy::for($case)->urgentResolverRoles() === ['radiologist'];
            $referred = $open->stage === 'referred';
            $alert = [
                'title' => __('Urgent alert open: routine steps are paused'),
                'detail' => $physicianOnly
                    ? ($referred
                        ? __('Physician review was requested. As the radiologist, read the assessment and resolve the alert with a justification.')
                        : __('As the nurse: acknowledge the alert, document the in-person assessment, then request physician review (this institution requires a physician to resolve).'))
                    : __('As the nurse: acknowledge the alert, document the in-person assessment, then resolve it with a justification (or request physician review).'),
            ] + $go($physicianOnly && $referred ? 'radiologist' : 'nurse');
        }

        return [
            'alert' => $alert,
            'institution' => ['id' => $institution->id, 'name' => $institution->name, 'presetLabel' => $institution->preset->label()],
            'otherInstitution' => $other ? ['id' => $other->id, 'name' => $other->name, 'presetLabel' => $other->preset->label()] : null,
            'caseId' => $case?->id,
            'caseState' => $s?->label(),
            'steps' => $steps,
            'current' => $current,
            'extras' => $extras,
        ];
    }
}
