<?php

namespace App\Http\Controllers\Staff;

use App\Domain\AfterSign\AfterSignPresenter;
use App\Domain\Cases\CasePresenter;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Protocols\ProtocolRecommender;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\WorkflowEngine;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\ImagingCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CaseController extends Controller
{
    public function show(Request $request, ImagingCase $case, CasePresenter $presenter): Response|RedirectResponse
    {
        Gate::authorize('view', $case);
        if ($request->user()->role === Role::Patient) {
            return redirect()->route('patient.case', $case);
        }

        return Inertia::render('staff/case', $presenter->staffView($case, $request->user()) + [
            'ruleset' => fn () => ScreeningEngine::describe(), // static; excluded from the background poll
            'aftersign' => app(AfterSignPresenter::class)->forCase($case, $request->user()),
        ]);
    }

    /** Marie's protocol recommendation (JSON; cached per case version and safety facts, human decides). */
    public function protocolRecommendation(Request $request, ImagingCase $case, ProtocolRecommender $recommender): JsonResponse
    {
        Gate::authorize('view', $case);
        abort_unless(in_array($request->user()->role, [Role::Radiologist, Role::Technologist], true), 403);

        return response()->json($recommender->for($case, $request->user(), $request->boolean('refresh')));
    }

    /** Clients send action names only; the server resolves target states. */
    public function action(Request $request, ImagingCase $case, string $action, WorkflowEngine $engine): RedirectResponse
    {
        Gate::authorize('view', $case);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'question' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:1000'],
            'protocol_id' => ['nullable', 'integer'],
            'decision' => ['nullable', 'string', 'max:40'],
            'evidence_ids' => ['nullable', 'array', 'max:12'],
            'evidence_ids.*' => ['string', 'max:80'],
            'reviewed_findings' => ['nullable', 'array', 'max:40'],
            'reviewed_findings.*' => ['string', 'max:120'],
            'agent_run_id' => ['nullable', 'integer'],
        ]);

        if (isset($data['agent_run_id']) && ! $case->agentRuns()->where('id', $data['agent_run_id'])->exists()) {
            unset($data['agent_run_id']);
        }

        $engine->perform($case, $action, $request->user(), $data, (int) $data['version']);

        // The action's own (translated) label, e.g. "Done: Confirm safety check."
        $label = app(WorkflowEngine::class)->actionLabel($case, $action) ?? str_replace('_', ' ', $action);
        $message = __('Done: :action.', ['action' => $label]);
        // After an urgent alert is resolved, the remaining work is recalculated and the next step is said explicitly.
        if ($action === 'resolve_urgent_alert') {
            $case->refresh();
            $next = collect($engine->availableActions($case, $request->user()))->first(fn ($a) => $a['blockedReason'] === null && $a['name'] !== 'resolve_urgent_alert');
            $blocked = collect($engine->availableActions($case, $request->user()))->first(fn ($a) => $a['name'] !== 'resolve_urgent_alert');
            $message .= ' '.match (true) {
                $case->state->isTerminal() => __('The exam stays :state; the alert record is kept.', ['state' => $case->state->label()]),
                (bool) $next => __('Next for you: :action.', ['action' => $next['label']]),
                (bool) $blocked => __('Next: :action — still blocked: :reason', ['action' => $blocked['label'], 'reason' => $blocked['blockedReason']]),
                default => __('Next: :owner continues the case.', ['owner' => app(CasePresenter::class)->ownerFor($case) ?? __('the care team')]),
            };
        }

        return back()->with('success', $message);
    }

    /** Nurse/staff confirm, correct or supplement facts. Originals are never erased. */
    public function facts(Request $request, ImagingCase $case, FactService $facts): RedirectResponse
    {
        Gate::authorize('recordStaffFacts', $case);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.key' => ['required', 'string', 'max:60'],
            'items.*.value' => ['required'],
            'items.*.unit' => ['nullable', 'string', 'in:mg/dL,umol/L'],
            'items.*.observed_on' => ['nullable', 'date', 'before_or_equal:today'],
            'items.*.note' => ['nullable', 'string', 'max:500'],
            'items.*.supersedes_id' => ['nullable', 'integer'],
        ]);

        // Urgency is managed only through the alert lifecycle (acknowledge → assess → resolve), never by editing the fact.
        if (collect($data['items'])->contains(fn ($i) => ($i['key'] ?? null) === 'urgent_symptoms')) {
            return back()->with('error', __('Urgent symptoms are managed in the urgent alert panel (assessment and resolution), not by editing the fact.'));
        }

        // Source note required for staff-entered values: who/what it came from.
        $facts->record($case, $request->user(), FactSource::StaffConfirmed, $data['items'], (int) $data['version'],
            'Recorded by '.$request->user()->role->label());

        return back()->with('success', __('Saved with provenance. Original answers are preserved.'));
    }
}
