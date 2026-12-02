<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CasePresenter;
use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\PolicyVersioning;
use App\Domain\Workflow\WorkflowPolicy;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Protocol;
use App\Models\SandboxSetting;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Institution admin: own institution only. No clinical record access; audit shows event metadata only.
 *
 * Public demo isolation (server-side):
 * - A sandbox admin's toggles are stored per sandbox (sandbox_settings) and apply only to that sandbox's cases.
 * - The shared demo admin (no sandbox) is read-only in DEMO_MODE: its toggles would change the workflow for
 *   every visitor of the shared seed.
 * - The audit log is scoped to the admin's own sandbox (or to the shared seed).
 */
class AdminController extends Controller
{
    /**
     * Shared (non-sandbox) demo identities can never change institution-wide settings, whatever DEMO_MODE says
     * (turning the demo off must not widen a synthetic identity's privileges; such sessions are revoked anyway).
     */
    public static function readOnly(User $user): bool
    {
        return $user->is_demo && $user->sandbox_key === null;
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $institution = $user->institution;
        $key = $user->sandbox_key;

        return Inertia::render('admin/index', [
            'institution' => ['name' => $institution->name, 'preset' => $institution->preset->value, 'presetLabel' => $institution->preset->label()],
            'scope' => $key !== null ? 'sandbox' : 'institution',
            'readOnly' => self::readOnly($user),
            'policy' => WorkflowPolicy::forUser($user)->toArray(),
            'defaults' => WorkflowPolicy::defaults($institution->preset),
            'reviewFlagOptions' => collect(ScreeningEngine::describe()['rules'])
                ->where('outcome', 'CLINICIAN_REVIEW_REQUIRED')->pluck('id')->values(),
            'unknownRules' => collect(ScreeningEngine::describe()['rules'])->whereIn('id', WorkflowPolicy::UNKNOWN_RULES)
                ->map(fn ($r) => ['id' => $r['id'], 'message' => __($r['message'])])->values(),
            'unknownOutcomeOptions' => WorkflowPolicy::UNKNOWN_OUTCOME_OPTIONS,
            'audit' => AuditEvent::with('actor')->where('institution_id', $institution->id)
                ->when($key === null, fn ($q) => $q->whereNull('sandbox_key'), fn ($q) => $q->where('sandbox_key', $key))
                ->latest('id')->limit(100)->get()->map(fn ($e) => [
                    'id' => $e->id,
                    'type' => $e->event_type,
                    'label' => CasePresenter::eventLabel($e->event_type),
                    'actor' => $e->actor?->name ?? __('System'),
                    'role' => $e->actor_role,
                    'caseId' => $e->imaging_case_id,
                    'fields' => $e->changed_fields ?? [],
                    'from' => $e->from_state,
                    'to' => $e->to_state,
                    'version' => $e->case_version,
                    'at' => $e->created_at?->toIso8601String(),
                ]),
            'protocols' => Protocol::where('institution_id', $institution->id)->orderBy('code')->get(['id', 'code', 'name', 'status', 'standing_eligible']),
            'evidence' => EvidenceCatalog::all()->map(fn ($s) => ['id' => $s->id, 'title' => $s->title, 'status' => $s->status, 'urlStatus' => $s->url_status]),
            'ruleset' => collect(ScreeningEngine::describe())->only(['id', 'version', 'status', 'title']),
            'demoMode' => (bool) config('radcentria.demo_mode'),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (self::readOnly($user)) {
            return back()->with('error', __('The shared demo admin is read-only: its settings would change the workflow for every visitor. Start a fresh sandbox case to try the toggles on your own private team.'));
        }
        $institution = $user->institution;
        $flags = collect(ScreeningEngine::describe()['rules'])->where('outcome', 'CLINICIAN_REVIEW_REQUIRED')->pluck('id')->all();
        $data = $request->validate([
            'nursing_verification_required' => ['required', 'boolean'],
            'consent_required' => ['sometimes', 'boolean'],
            // Who may resolve an urgent alert after assessment. Either way an assessment is required and nursing can
            // always acknowledge, assess and refer: the guard itself can never be switched off.
            'urgent_resolution' => ['sometimes', Rule::in(['nurse_or_radiologist', 'radiologist'])],
            'protocol_assignment_actor' => ['required', Rule::in(['technologist', 'radiologist'])],
            'physician_review_trigger' => ['required', Rule::in(['any_flag', 'specific_flags'])],
            'review_flags' => ['array'],
            'review_flags.*' => ['string', Rule::in($flags)],
            // Unknown answers: "information required" or "clinician review" — clearance is not an option.
            'unknown_outcomes' => ['sometimes', 'array'],
            'unknown_outcomes.*' => ['string', Rule::in(WorkflowPolicy::UNKNOWN_OUTCOME_OPTIONS)],
        ]);
        if (isset($data['unknown_outcomes'])) {
            $data['unknown_outcomes'] = array_intersect_key($data['unknown_outcomes'], array_flip(WorkflowPolicy::UNKNOWN_RULES));
        }
        if ($user->sandbox_key !== null) {
            // Private to this sandbox: the institution row and other visitors are untouched.
            $row = SandboxSetting::firstOrNew(['sandbox_key' => $user->sandbox_key, 'institution_id' => $institution->id]);
            $row->settings = array_merge($row->settings ?? [], $data);
            $row->save();
        } else {
            $institution->settings = array_merge($institution->settings ?? [], $data);
            $institution->save();
        }
        AuditLogger::record('admin.settings_updated', $user, null, array_keys($data), institutionId: $institution->id);
        // Explicitly apply the new policy to active cases: new version, audit, revalidation (HOLD when needed).
        $r = app(PolicyVersioning::class)->applyToActiveCases($institution->refresh(), $user->sandbox_key, $user);

        return back()->with('success', ($user->sandbox_key !== null
            ? __('Workflow settings saved for your sandbox only. Safety gates (missing data, urgent, out-of-scope) cannot be disabled.')
            : __('Workflow settings saved. Safety gates (missing data, urgent, out-of-scope) cannot be disabled.'))
            .' '.__('Policy applied to :applied active case(s); :held put on hold for re-review.', ['applied' => $r['applied'], 'held' => $r['held']]));
    }
}
