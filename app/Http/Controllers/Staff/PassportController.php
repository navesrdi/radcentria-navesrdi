<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Passport\PassportException;
use App\Domain\Passport\PassportService;
use App\Domain\Workflow\WorkflowEngine;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class PassportController extends Controller
{
    public function scan(): Response
    {
        return Inertia::render('staff/passport-scan');
    }

    /** Manual code entry (fallback) or token from the camera scanner. */
    public function redeem(Request $request, PassportService $passports, WorkflowEngine $engine): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40'],
            'token' => ['nullable', 'string', 'max:200'],
        ]);
        abort_unless(($data['code'] ?? null) || ($data['token'] ?? null), 422);

        try {
            $case = $passports->redeem($request->user(), $data['token'] ?? null, $data['code'] ?? null);
        } catch (PassportException $e) {
            return back()->with('error', $e->getMessage());
        }

        return $this->openCase($request, $case, $passports, $engine);
    }

    /**
     * The QR target. Without a staff session it reveals nothing (no case data, no validity hint).
     */
    public function open(Request $request, string $token, PassportService $passports, WorkflowEngine $engine): SymfonyResponse
    {
        $user = $request->user();
        if (! $user || ! $user->role->isStaff() || $user->role === Role::Admin) {
            return Inertia::render('passport-signin', ['signedInAsPatient' => $user?->role === Role::Patient])
                ->toResponse($request)->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
        }
        try {
            $case = $passports->redeem($user, $token, null);
        } catch (PassportException $e) {
            return redirect()->route('passport.scan')->with('error', $e->getMessage());
        }

        return $this->openCase($request, $case, $passports, $engine);
    }

    private function openCase(Request $request, $case, PassportService $passports, WorkflowEngine $engine): RedirectResponse
    {
        if (PassportService::shouldStartNursing($case, $request->user())) {
            $engine->perform($case, 'start_nursing_review', $request->user(), [], $case->version);
        }

        return redirect()->route('cases.show', $case)->with('success', 'Passport redeemed — showing the latest case version.');
    }
}
