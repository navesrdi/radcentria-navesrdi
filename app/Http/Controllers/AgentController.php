<?php

namespace App\Http\Controllers;

use App\Domain\Agent\AgentRunner;
use App\Domain\Agent\BudgetGuard;
use App\Enums\Role;
use App\Models\AgentRun;
use App\Models\ImagingCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AgentController extends Controller
{
    public function start(Request $request, ImagingCase $case, AgentRunner $runner, BudgetGuard $budget): JsonResponse
    {
        Gate::authorize('view', $case);
        $user = $request->user();
        abort_if($user->role === Role::Admin, 403);

        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:1000'],
            'mode' => ['nullable', 'in:chat,escalation_draft'],
        ]);
        $mode = $data['mode'] ?? 'chat';
        // The channel is the user's own role — never client-chosen.
        $channel = $user->role->value;

        if ($mode === 'escalation_draft') {
            abort_unless($user->role === Role::Technologist, 403);
        } elseif (trim((string) ($data['message'] ?? '')) === '') {
            return response()->json(['message' => __('Please type a message.')], 422);
        }
        // A possibly current emergency is handled by the deterministic rule even when the assistant quota is used up.
        $urgent = $channel === 'patient' && $mode === 'chat' && \App\Domain\Safety\UrgencyService::classify((string) ($data['message'] ?? '')) === 'current';
        if (! $urgent && $budget->tooManyRequests($user)) {
            return response()->json(['message' => __('Too many assistant requests. Please wait a minute.')], 429);
        }

        $run = $runner->start($case, $user, $channel, $data['message'] ?? null, $mode);

        return response()->json($runner->state($run));
    }

    public function step(Request $request, AgentRun $run, AgentRunner $runner): JsonResponse
    {
        abort_unless($run->user_id === $request->user()->id, 404);
        Gate::authorize('view', $run->imagingCase);

        return response()->json($runner->state($runner->step($run)));
    }
}
