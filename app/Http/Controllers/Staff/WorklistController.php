<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Cases\CaseAccess;
use App\Domain\Cases\CasePresenter;
use App\Domain\Workflow\WorkflowEngine;
use App\Domain\Workflow\WorkflowPolicy;
use App\Http\Controllers\Controller;
use App\Models\ImagingCase;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WorklistController extends Controller
{
    public function __invoke(Request $request, CasePresenter $presenter, WorkflowEngine $engine): Response
    {
        $user = $request->user();
        $cases = CaseAccess::scopeVisible(ImagingCase::query(), $user)
            ->with('patient', 'latestScreening', 'protocol', 'institution')
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get();

        $mine = [];
        $others = [];
        foreach ($cases as $case) {
            $row = $presenter->worklistRow($case, $user->role);
            $actions = $engine->availableActions($case, $user);
            $row['nextAction'] = $actions[0]['label'] ?? null;
            if ($actions) {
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
            'policy' => WorkflowPolicy::forInstitution($user->institution)->toArray(),
            'sandboxCaseId' => \App\Domain\Demo\Sandbox::case($request)?->id,
        ]);
    }
}
