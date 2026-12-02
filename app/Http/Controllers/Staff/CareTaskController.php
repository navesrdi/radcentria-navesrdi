<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CaseAccess;
use App\Http\Controllers\Controller;
use App\Models\CareTask;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Human resolution of a post-exam task (Sprint 5, 3.5). Same institution and sandbox only; a note is required. */
class CareTaskController extends Controller
{
    public function resolve(Request $request, CareTask $task): RedirectResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->role->value, CareTask::RESOLVER_ROLES, true), 403);
        // Same policy as the case (institution, sandbox, role and assignment); nothing about the task is revealed otherwise.
        abort_unless($task->institution_id === $user->institution_id && $task->sandbox_key === $user->sandbox_key
            && $task->imagingCase && CaseAccess::canView($user, $task->imagingCase), 404);
        $data = $request->validate(['resolution' => ['required', 'string', 'min:5', 'max:1000']]);
        $affected = CareTask::where('id', $task->id)->where('status', 'OPEN')->update([
            'status' => 'RESOLVED', 'resolution' => $data['resolution'], 'resolved_by' => $user->id, 'resolved_at' => now(), 'updated_at' => now(),
        ]);
        if ($affected !== 1) {
            return back()->with('error', __('This task was already resolved.'));
        }
        AuditLogger::record('care_task.resolved', $user, $task->imagingCase, ['status']);

        return back()->with('success', __('Task resolved and recorded.'));
    }
}
