<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CasePresenter;
use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\WorkflowPolicy;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Protocol;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Institution admin: own institution only. No clinical record access; audit shows event metadata only.
 */
class AdminController extends Controller
{
    public function index(Request $request): Response
    {
        $institution = $request->user()->institution;

        return Inertia::render('admin/index', [
            'institution' => ['name' => $institution->name, 'preset' => $institution->preset->value, 'presetLabel' => $institution->preset->label()],
            'policy' => WorkflowPolicy::forInstitution($institution)->toArray(),
            'defaults' => WorkflowPolicy::defaults($institution->preset),
            'reviewFlagOptions' => collect(ScreeningEngine::describe()['rules'])
                ->where('outcome', 'CLINICIAN_REVIEW_REQUIRED')->pluck('id')->values(),
            'unknownRules' => collect(ScreeningEngine::describe()['rules'])->whereIn('id', WorkflowPolicy::UNKNOWN_RULES)
                ->map(fn ($r) => ['id' => $r['id'], 'message' => $r['message']])->values(),
            'unknownOutcomeOptions' => WorkflowPolicy::UNKNOWN_OUTCOME_OPTIONS,
            'audit' => AuditEvent::with('actor')->where('institution_id', $institution->id)->latest('id')->limit(100)->get()->map(fn ($e) => [
                'id' => $e->id,
                'type' => $e->event_type,
                'label' => CasePresenter::eventLabel($e->event_type),
                'actor' => $e->actor?->name ?? 'System',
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
        $institution = $request->user()->institution;
        $flags = collect(ScreeningEngine::describe()['rules'])->where('outcome', 'CLINICIAN_REVIEW_REQUIRED')->pluck('id')->all();
        $data = $request->validate([
            'nursing_verification_required' => ['required', 'boolean'],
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
        $institution->settings = array_merge($institution->settings ?? [], $data);
        $institution->save();
        AuditLogger::record('admin.settings_updated', $request->user(), null, array_keys($data), institutionId: $institution->id);

        return back()->with('success', 'Workflow settings saved. Safety gates (missing data, urgent, out-of-scope) cannot be disabled.');
    }
}
