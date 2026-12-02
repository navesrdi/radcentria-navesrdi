<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Safety\UrgencyService;
use App\Http\Controllers\Controller;
use App\Models\ImagingCase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Urgent alert lifecycle steps before resolution: acknowledge, document the in-person assessment, request physician
 * review. Resolution itself is the versioned workflow action `resolve_urgent_alert` (policy decides who may resolve).
 */
class UrgentAlertController extends Controller
{
    public function step(Request $request, ImagingCase $case, int $alert, string $step, UrgencyService $urgency): RedirectResponse
    {
        Gate::authorize('view', $case);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'assessment' => ['nullable', 'string', 'max:1000'],
            'action_taken' => ['nullable', 'string', 'max:1000'],
            'question' => ['nullable', 'string', 'max:1000'],
        ]);
        $user = $request->user();
        $version = (int) $data['version'];

        match ($step) {
            'acknowledge' => $urgency->acknowledge($case, $user, $alert, $version),
            'assess' => $urgency->assess($case, $user, $alert, $version, (string) ($data['assessment'] ?? ''), (string) ($data['action_taken'] ?? '')),
            'refer' => $urgency->refer($case, $user, $alert, $version, (string) ($data['question'] ?? '')),
        };

        return back()->with('success', match ($step) {
            'acknowledge' => __('Alert acknowledged. It stays open until it is resolved after assessment.'),
            'assess' => __('Assessment recorded. The alert stays open until it is resolved.'),
            'refer' => __('Physician review requested (in this simulation, nobody outside the platform is notified).'),
        });
    }
}
