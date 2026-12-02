<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Cases\CaseAccess;
use App\Domain\Cases\CasePresenter;
use App\Domain\Demo\Sandbox;
use App\Domain\Workflow\WorkflowEngine;
use App\Domain\Workflow\WorkflowPolicy;
use App\Http\Controllers\Controller;
use App\Models\CareTask;
use App\Models\ImagingCase;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WorklistController extends Controller
{
    public function __invoke(Request $request, CasePresenter $presenter, WorkflowEngine $engine): Response
    {
        $user = $request->user();
        // Urgent cases first, BEFORE any limit: an open urgent alert is never cut off by the page size.
        $urgentIds = CaseAccess::scopeVisible(ImagingCase::query(), $user)
            ->whereHas('urgentAlerts', fn ($q) => $q->where('status', 'OPEN'))->pluck('id');
        $recent = CaseAccess::scopeVisible(ImagingCase::query(), $user)->whereNotIn('id', $urgentIds)
            ->orderByDesc('updated_at')->limit(200)->pluck('id');
        $cases = ImagingCase::whereIn('id', $urgentIds->merge($recent))
            ->with('patient', 'latestScreening', 'protocol', 'institution')
            ->orderByDesc('updated_at')
            ->get();

        $mine = [];
        $others = [];
        foreach ($cases as $case) {
            $row = $presenter->worklistRow($case, $user->role);
            $actions = $engine->availableActions($case, $user);
            // Never suggest a blocked action: the first executable one, else say it is blocked and why.
            $runnable = array_values(array_filter($actions, fn ($a) => $a['blockedReason'] === null));
            $row['nextAction'] = $runnable[0]['label'] ?? null;
            $row['nextActionBlocked'] = $runnable === [] && $actions !== [] ? $actions[0]['label'] : null;
            $row['owner'] = $presenter->ownerFor($case);
            // An open urgent alert is everyone's first task on the care team (acknowledge, assess, refer or resolve).
            // Cancelling or closing the exam never resolves an urgent condition: the alert stays in the queue until resolved.
            $urgentTask = $row['urgent'] && in_array($user->role->value, ['nurse', 'technologist', 'radiologist'], true);
            if ($urgentTask) {
                $row['nextAction'] = $row['urgentStage'] === 'referred' && $user->role->value === 'radiologist'
                    ? __('Physician review requested: urgent alert') : __('Handle the urgent alert');
                $row['nextActionBlocked'] = null;
            }
            if ($actions || $urgentTask) {
                $mine[] = $row;
            } elseif (! $case->state->isTerminal()) {
                $others[] = $row;
            }
        }

        // Deterministic priority: urgent alert > on hold > needs a clinician > routine; then scheduled time, then id.
        $order = fn (array $rows) => collect($rows)->sortBy([['priority', 'asc'], ['scheduledAt', 'asc'], ['id', 'asc']])->values()->all();
        $mine = $order($mine);
        $others = $order($others);

        return Inertia::render('staff/worklist', [
            'queue' => $mine,
            'others' => $others,
            'completed' => $cases->filter(fn ($c) => $c->state->isTerminal())->take(20)->map(fn ($c) => $presenter->worklistRow($c))->values(),
            'policy' => WorkflowPolicy::forUser($user)->toArray(),
            // Post-exam tasks (e.g. symptoms after the case was closed) for this team, open first.
            'careTasks' => in_array($user->role->value, CareTask::RESOLVER_ROLES, true)
                ? CareTask::where('institution_id', $user->institution_id)
                    ->where(fn ($q) => $user->sandbox_key === null ? $q->whereNull('sandbox_key') : $q->where('sandbox_key', $user->sandbox_key))
                    ->whereIn('imaging_case_id', CaseAccess::scopeVisible(ImagingCase::query(), $user)->select('id'))
                    ->with('imagingCase.patient')->orderByRaw("status = 'OPEN' desc")->orderByDesc('id')->limit(30)->get()
                    ->map(fn ($t) => ['id' => $t->id, 'caseId' => $t->imaging_case_id, 'reference' => $t->imagingCase->reference, 'patient' => $t->imagingCase->patient->name,
                        'kind' => $t->kindLabel(), 'status' => $t->status, 'source' => $t->source, 'createdAt' => $t->created_at->toIso8601String(),
                        'assignee' => __(ucfirst($t->assignee_role)), 'resolution' => $t->resolution, 'resolvedAt' => $t->resolved_at?->toIso8601String()])->values()
                : [],
            'sandboxCaseId' => Sandbox::case($request)?->id,
        ]);
    }
}
