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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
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
        ]);
        $institution->settings = array_merge($institution->settings ?? [], $data);
        $institution->save();
        AuditLogger::record('admin.settings_updated', $request->user(), null, array_keys($data), institutionId: $institution->id);

        return back()->with('success', 'Workflow settings saved. Safety gates (missing data, urgent, out-of-scope) cannot be disabled.');
    }

    public function resetDemo(Request $request): RedirectResponse
    {
        abort_unless(config('radcentria.demo_mode'), 404);
        Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', 'Demo reset to the synthetic seed.');
    }
}
