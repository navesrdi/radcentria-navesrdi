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
            return redirect()->route('passport.scan')->with('error', __($e->getMessage()));
        }

        return $this->openCase($request, $case, $passports, $engine);
    }

    /**
     * The QR target. GET never changes state: it never redeems the token (link previews, prefetchers and
     * browser history must not consume a passport). Without a staff session it reveals nothing (no case data,
     * no validity hint); with one, it shows a confirmation that POSTs to the authenticated redeem endpoint.
     */
    public function open(Request $request, string $token): SymfonyResponse
    {
        $user = $request->user();
        $staff = $user && $user->role->isStaff() && $user->role !== Role::Admin;
        $page = $staff
            ? Inertia::render('staff/passport-confirm', ['token' => $token])
            : Inertia::render('passport-signin', ['signedInAsPatient' => $user?->role === Role::Patient]);

        return $page->toResponse($request)->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
    }

    private function openCase(Request $request, $case, PassportService $passports, WorkflowEngine $engine): RedirectResponse
    {
        if (PassportService::shouldStartNursing($case, $request->user())) {
            $engine->perform($case, 'start_nursing_review', $request->user(), [], $case->version);
        }

        return redirect()->route('cases.show', $case)->with('success', __('Passport redeemed — showing the latest case version.'));
    }
}
