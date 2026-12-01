<?php

namespace App\Domain\Demo;

use App\Domain\Workflow\CaseState;
use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Guided demo panel for judges (P1): a step list with one-click deep links that follows the visitor's
 * own sandbox case through the workflow. Only in DEMO_MODE; synthetic users only.
 */
class DemoGuide
{
    public const ALLOWED_REDIRECTS = ['/passport/scan', '/fhir', '/admin', '/worklist', '/evidence', '/protocols', '/aftersign'];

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
            ['key' => 'sandbox', 'title' => 'Start a fresh sandbox case', 'detail' => 'You become a synthetic patient with your own case — concurrent judges don\'t collide.', 'done' => (bool) $case] + $go(null, '/'),
            ['key' => 'patient', 'title' => 'Patient: pre-screening by chat or checklist, then submit', 'detail' => 'Mention a prior reaction (e.g. "I had hives after CT dye"). Confirm what the assistant noted. A passport QR appears.', 'done' => $past()] + $go('patient'),
            ['key' => 'nurse', 'title' => 'Nurse: redeem the Imaging Passport and validate facts', 'detail' => 'Scan Imaging Passport → enter the code. Confirm each answer (originals preserved), add a creatinine, complete the review.', 'done' => $past(CaseState::IntakeSubmitted, CaseState::NursingReview)] + $go('nurse', '/passport/scan'),
        ];
        if ($physicianFirst) {
            $steps[] = ['key' => 'rad-assign', 'title' => 'Radiologist: record an explicit decision (approve or modify) with a rationale', 'detail' => 'Physician-first: the radiologist protocols first. With screening flags, a routine assignment is blocked: only an explicit, documented decision resolves the exception.', 'done' => $reached(CaseState::ProtocolAssigned, ...$late)] + $go('radiologist');
            $steps[] = ['key' => 'tech-close', 'title' => 'Technologist: acknowledge the decision, simulated acquisition, close', 'detail' => 'The central safety guard re-checks urgency, exceptions and protocol compatibility at every step.', 'done' => $reached(CaseState::Complete)] + $go('technologist');
        } else {
            $steps[] = ['key' => 'tech-escalate', 'title' => 'Technologist: select protocol → blocked → assistant drafts escalation', 'detail' => 'Watch the tool steps and sources. Ask "What kVp should I use?" to see the assistant abstain. A human sends the escalation.', 'done' => $reached(CaseState::Escalated, CaseState::Hold, CaseState::InformationRequired, ...$late)] + $go('technologist');
            $steps[] = ['key' => 'rad-decide', 'title' => 'Radiologist: review changes and sources, record a decision', 'detail' => 'Simulated decision with rationale — the AI never decides.', 'done' => $reached(...$late)] + $go('radiologist');
            $steps[] = ['key' => 'tech-close', 'title' => 'Technologist: decision returned → acquire → close', 'detail' => 'The loop closes; the timeline shows the full audit trail.', 'done' => $reached(CaseState::Complete)] + $go('technologist');
        }

        $current = null;
        foreach ($steps as $i => $st) {
            if (! $st['done']) {
                $current = $i;
                break;
            }
        }

        $extras = array_values(array_filter([
            \App\Domain\AfterSign\AfterSignService::enabled()
                ? ['key' => 'aftersign', 'title' => 'AfterSign: signed report → follow-up loop', 'detail' => 'Radiologist → AfterSign: approve the drafted recommendation, send it, acknowledge it in the demo inbox.'] + $go('radiologist', '/aftersign')
                : null,
        ]));
        $extras = [...$extras, ...[
            ['key' => 'fhir', 'title' => 'SIIM FHIR import (Live/Offline badge)', 'detail' => 'Nurse → Import from SIIM FHIR.'] + $go('nurse', '/fhir'),
            ['key' => 'admin', 'title' => 'Admin: workflow toggles and audit log', 'detail' => 'Switch who assigns protocols; safety gates stay on.'] + $go('admin', '/admin'),
            ['key' => 'rules', 'title' => 'Evidence & deterministic rules', 'detail' => 'DRAFT rule set and curated sources.'] + $go('radiologist', '/evidence'),
        ]];

        return [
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
