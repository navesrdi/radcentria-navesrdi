<?php

namespace App\Domain\Demo;

use App\Domain\AfterSign\AfterSignService;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\FollowupItem;
use App\Models\ImagingOrder;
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

        // Steps derive from the scenario the judge picked, the institution workflow, the case's real state and what is
        // still pending — never one generic sequence. The guide never advances anything itself.
        $scenario = $case?->scenario;
        $open = $case ? $case->urgentAlerts()->where('status', 'OPEN')->latest('id')->first() : null;
        $lastAlert = $case ? $case->urgentAlerts()->latest('id')->first() : null;
        $items = $case ? FollowupItem::where('imaging_case_id', $case->id)->whereNotIn('status', ['REJECTED', 'SUPERSEDED'])->get() : collect();
        $itemAt = fn (array $statuses) => $items->isNotEmpty() && $items->every(fn ($i) => in_array($i->status, $statuses, true));
        $approvedOrLater = ['APPROVED', 'COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING', 'RESOLVED'];
        $sentOrLater = ['COMMUNICATED', 'ACKNOWLEDGED', 'FOLLOW_UP_PENDING', 'RESOLVED'];
        $ackOrLater = ['ACKNOWLEDGED', 'FOLLOW_UP_PENDING', 'RESOLVED'];

        $steps = [['key' => 'sandbox', 'title' => __('Start a fresh sandbox case'), 'detail' => __('You become a synthetic patient with your own case — concurrent judges don\'t collide.'), 'done' => (bool) $case] + $go(null, '/')];
        $patientStep = fn (string $detail) => ['key' => 'patient', 'title' => __('Patient: answer the pre-screening, then submit'), 'detail' => $detail, 'done' => $past()] + $go('patient');
        $nurseStep = fn (string $detail) => ['key' => 'nurse', 'title' => __('Nurse: import the Imaging Passport and validate the answers'), 'detail' => $detail, 'done' => $past(CaseState::IntakeSubmitted, CaseState::NursingReview)] + $go('nurse', '/passport/scan');
        $nurseDetail = __('Press "Import patient\'s Imaging Passport" (no camera needed in the guided demo). Confirm each answer (originals are kept), add a creatinine, complete the review.');

        switch ($scenario) {
            case 'sandbox_protocol':
                $order = ImagingOrder::where('sandbox_key', $case->sandbox_key)->where('institution_id', $case->institution_id)->orderBy('id')->first();
                $verified = $order && collect($order->fields ?? [])->contains(fn ($f) => ($f['state'] ?? null) === 'verified');
                $decided = $order && ! empty($order->proposal['decision']);
                $steps[0]['done'] = true;
                $steps[] = ['key' => 'pi-read', 'title' => __('Radiologist: compare the requisition with what was understood'), 'detail' => __('Each field shows the exact excerpt it came from. Negated or historical statements are listed apart and never trigger an adaptation.'), 'done' => $verified || $decided] + $go('radiologist', '/orders');
                $steps[] = ['key' => 'pi-decide', 'title' => __('Radiologist: decide on the proposal'), 'detail' => __('Accept or reject each suggested adaptation one by one. The base protocol is DRAFT, so it cannot be confirmed: forward it or request information, with a note.'), 'done' => $decided] + $go('radiologist', '/orders');
                $steps[] = ['key' => 'pi-try', 'title' => __('Try a requisition of your own'), 'detail' => __('For example "CT abdomen and pelvis. Indication: abdominal pain." — no contrast is assumed: candidates and a question to the requester.'), 'done' => ImagingOrder::where('sandbox_key', $case->sandbox_key)->count() > 1] + $go('radiologist', '/orders');
                break;

            case 'sandbox_urgent':
                $physicianOnly = WorkflowPolicy::for($case)->urgentResolverRoles() === ['radiologist'];
                $stage = $lastAlert?->stage;
                $resolved = $lastAlert && $lastAlert->status === 'RESOLVED';
                $steps[0]['done'] = true;
                $steps[] = ['key' => 'u-ack', 'title' => __('Nurse: acknowledge the urgent alert'), 'detail' => __('The patient pressed "Need help now?" and sent an urgent alert. Acknowledging tells the patient the team has seen it; it never resolves the alert.'), 'done' => $resolved || ($stage && $stage !== 'registered')] + $go('nurse');
                $steps[] = ['key' => 'u-assess', 'title' => __('Nurse: document the in-person assessment and the action taken'), 'detail' => __('Both fields are required. Every other check (contrast, protocol) stays in place.'), 'done' => $resolved || ($lastAlert && $lastAlert->hasAssessment())] + $go('nurse');
                if ($physicianOnly) {
                    $steps[] = ['key' => 'u-refer', 'title' => __('Nurse: request physician review'), 'detail' => __('This institution requires a physician to resolve urgent alerts: the nurse refers, without getting stuck.'), 'done' => $resolved || $stage === 'referred'] + $go('nurse');
                    $steps[] = ['key' => 'u-resolve', 'title' => __('Radiologist: resolve the alert with a justification'), 'detail' => __('Read the nurse\'s assessment, then resolve. The routine path resumes with every other check intact.'), 'done' => $resolved] + $go('radiologist');
                } else {
                    $steps[] = ['key' => 'u-resolve', 'title' => __('Nurse: resolve the alert with a justification'), 'detail' => __('This institution lets the nurse (or the radiologist) resolve after the assessment. Requesting physician review is also possible.'), 'done' => $resolved] + $go('nurse');
                }
                $steps[] = ['key' => 'u-resume', 'title' => __('Nurse: continue the routine validation'), 'detail' => __('After the alert, the next available action appears at the top of the case: validate the answers and complete the review.'), 'done' => $resolved && $past(CaseState::IntakeSubmitted, CaseState::NursingReview)] + $go('nurse');
                break;

            case 'sandbox_aftersign':
                $steps[0]['done'] = true;
                $patientRead = $items->isNotEmpty() && $items->every(fn ($i) => $i->patient_ack_at !== null || ! $i->patient_message);
                $steps[] = ['key' => 'as-approve', 'title' => __('Radiologist: review each drafted recommendation (approve or reject)'), 'detail' => __('Each one is quoted verbatim from the signed report. Approve, edit or reject every draft: nothing is sent without your approval.'), 'done' => $itemAt($approvedOrLater)] + $go('radiologist', '/aftersign');
                $steps[] = ['key' => 'as-send', 'title' => __('Send it to the requesting physician (simulated)'), 'detail' => __('It goes to the labeled demo inbox; nothing leaves the platform.'), 'done' => $itemAt($sentOrLater)] + $go('radiologist', '/aftersign');
                $steps[] = ['key' => 'as-ack', 'title' => __('Acknowledge receipt in the demo inbox'), 'detail' => __('As the simulated requesting physician, confirm you received it. Sent and received are different events.'), 'done' => $itemAt($ackOrLater)] + $go('radiologist', '/aftersign');
                $steps[] = ['key' => 'as-patient', 'title' => __('Patient: read the plain-language next step'), 'detail' => __('The patient sees only clinician-approved, communicated messages, and confirms reading them.'), 'done' => $patientRead] + $go('patient');
                break;

            case 'sandbox_mri':
                $steps[] = $patientStep(__('Mention an implant you cannot identify (e.g. "a stimulator in my back after surgery; I don\'t know the brand"). Confirm what Marie noted, then submit.'));
                $steps[] = $nurseStep(__('Validate the answers, then record the implant in the MRI Safety Navigator exactly as reported (model unknown). Nothing is cleared automatically.'));
                $steps[] = ['key' => 'mr-refer', 'title' => __('Refer the open implant question to the MR safety team'), 'detail' => __('An unidentified device needs its official documentation. The referral carries the case snapshot.'), 'done' => $reached(CaseState::Escalated, CaseState::Hold, CaseState::InformationRequired, ...$late) || $case?->decisions()->exists()] + $go('nurse');
                $steps[] = ['key' => 'mr-decide', 'title' => __('Radiologist (MR safety): record a decision'), 'detail' => __('While the device is unidentified, requesting information is the expected outcome. MR acquisition is never simulated in this demo.'), 'done' => (bool) $case?->decisions()->exists()] + $go('radiologist');
                break;

            case 'sandbox_routine':
                $steps[] = $patientStep(__('Routine journey: answer "No" to each question (no exceptions). A passport QR appears after you submit.'));
                $steps[] = $nurseStep($nurseDetail);
                if ($physicianFirst) {
                    $steps[] = ['key' => 'rad-assign', 'title' => __('Radiologist: assign the protocol (routine, no exception)'), 'detail' => __('No screening flag: a routine assignment with a short rationale is enough.'), 'done' => $reached(CaseState::ProtocolAssigned, ...$late)] + $go('radiologist');
                    $steps[] = ['key' => 'tech-ready', 'title' => __('Technologist: confirm the safety check'), 'detail' => __('The central guard re-checks urgency, the linked order, consent and protocol compatibility.'), 'done' => $reached(CaseState::ReadyForAcquisition, CaseState::AcquisitionComplete, CaseState::Complete)] + $go('technologist');
                } else {
                    $steps[] = ['key' => 'tech-ready', 'title' => __('Technologist: select the standing protocol and confirm the safety check'), 'detail' => __('No exception, so nothing needs the radiologist here. The central guard re-checks everything at each step.'), 'done' => $reached(CaseState::ReadyForAcquisition, CaseState::AcquisitionComplete, CaseState::Complete)] + $go('technologist');
                }
                $steps[] = ['key' => 'tech-close', 'title' => __('Technologist: record the simulated acquisition and close'), 'detail' => __('The timeline keeps the full audit trail.'), 'done' => $reached(CaseState::Complete)] + $go('technologist');
                break;

            default: // contrast safety (and the guided journey)
                $steps[] = $patientStep(__('Mention a prior reaction (e.g. "I had hives after CT dye"). Confirm what Marie noted. A passport QR appears.'));
                $steps[] = $nurseStep($nurseDetail);
                if ($physicianFirst) {
                    $steps[] = ['key' => 'rad-assign', 'title' => __('Radiologist: record an explicit decision (approve or modify) with a rationale'), 'detail' => __('Physician-first: with a screening flag, a routine assignment is blocked; tick each finding and decide.'), 'done' => $reached(CaseState::ProtocolAssigned, ...$late)] + $go('radiologist');
                    $steps[] = ['key' => 'tech-close', 'title' => __('Technologist: acknowledge the decision, simulated acquisition, close'), 'detail' => __('The central safety guard re-checks urgency, exceptions and protocol compatibility at every step.'), 'done' => $reached(CaseState::Complete)] + $go('technologist');
                } else {
                    $steps[] = ['key' => 'tech-escalate', 'title' => __('Technologist: select protocol → blocked → Marie drafts the escalation'), 'detail' => __('The safety check is blocked by the prior reaction. Ask Marie to draft the escalation; a human reviews and sends it.'), 'done' => $reached(CaseState::Escalated, CaseState::Hold, CaseState::InformationRequired, ...$late)] + $go('technologist');
                    $steps[] = ['key' => 'rad-decide', 'title' => __('Radiologist: review the escalation and record a decision'), 'detail' => __('Tick each finding, choose approve / modify / request information, with a rationale — the AI never decides.'), 'done' => $reached(...$late)] + $go('radiologist');
                    $steps[] = ['key' => 'tech-close', 'title' => __('Technologist: decision returned → acquire → close'), 'detail' => __('The loop closes; the timeline shows the full audit trail.'), 'done' => $reached(CaseState::Complete)] + $go('technologist');
                }
        }

        // The routine and contrast journeys continue to the report and the follow-up loop (AfterSign).
        if (AfterSignService::enabled() && in_array($scenario, [null, 'sandbox', 'sandbox_routine'], true)) {
            $signed = $case && ReportVersion::where('imaging_case_id', $case->id)->whereIn('status', ['final', 'amended'])->exists();
            $steps[] = ['key' => 'report', 'title' => __('Radiologist: sign the report; Marie drafts the follow-up'), 'detail' => __('On your case: Insert synthetic demo report → Sign final report. Recommendations are drafted only from explicit report text, quoted verbatim.'), 'done' => $signed] + $go('radiologist');
            $steps[] = ['key' => 'followup', 'title' => __('AfterSign: approve, send, and have receipt acknowledged'), 'detail' => __('Review & approve → Send → acknowledge in the labeled demo inbox (simulated requesting physician). Sent is not received.'), 'done' => $itemAt($ackOrLater)] + $go('radiologist', '/aftersign');
        }

        $current = null;
        foreach ($steps as $i => $st) {
            if (! $st['done']) {
                $current = $i;
                break;
            }
        }
        // Finishing the demo script is not the end of clinical follow-up: say what is still pending, if anything.
        $completion = null;
        if ($case && $current === null) {
            $pendingFollowUp = $items->contains(fn ($i) => ! in_array($i->status, ['RESOLVED'], true));
            $completion = match (true) {
                $pendingFollowUp => __('Demo steps done. Clinically, the follow-up stays pending: it is tracked until a clinician records it as resolved.'),
                $scenario === 'sandbox_mri' => __('Demo steps done. The device question stays open until its documentation is verified; MR acquisition is not simulated.'),
                default => __('Journey complete. Try another scenario or the other workflow example below.'),
            };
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
        if ($open && $scenario !== 'sandbox_urgent') {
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
            'completion' => $completion,
            'scenario' => $scenario,
            'extras' => $extras,
        ];
    }
}
