<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Passport\PassportException;
use App\Domain\Passport\PassportService;
use App\Domain\Workflow\WorkflowEngine;
use App\Domain\Workflow\WorkflowException;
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

        // Defined relation (Sprint 5): redemption is atomic and final on its own (one conditional UPDATE). Starting the
        // nursing review is a separate, best-effort step: if it fails (e.g. the case changed meanwhile), the passport
        // stays redeemed and the nurse simply starts the review from the case page (the action is still offered).
        try {
            $case = $passports->redeem($request->user(), $data['token'] ?? null, $data['code'] ?? null);
        } catch (PassportException $e) {
            return redirect()->route('passport.scan')->with('error', __($e->getMessage()));
        }
        try {
            if (PassportService::shouldStartNursing($case, $request->user())) {
                $engine->perform($case, 'start_nursing_review', $request->user(), [], $case->version);
            }
        } catch (WorkflowException) {
            return redirect()->route('cases.show', $case)->with('success', __('Passport redeemed. Start the nursing review from this page.'));
        }

        return redirect()->route('cases.show', $case)->with('success', __('Passport redeemed — showing the latest case version.'));
    }

    /**
     * The QR target. GET never changes state: it never redeems the token (link previews, prefetchers and
     * browser history must not consume a passport). Without a staff session it reveals nothing (no case data,
     * no validity hint); with one, it shows a confirmation that POSTs to the authenticated redeem endpoint.
     */
    public function open(Request $request, ?string $token = null): SymfonyResponse
    {
        // Sprint 5: QR codes now carry the token in the URL fragment (/p#t=...), which browsers never send to the
        // server, so it stays out of access logs, proxies and Referer headers. /p/{token} still works (old QRs).
        $user = $request->user();
        $staff = $user && $user->role->isStaff() && $user->role !== Role::Admin;
        $page = $staff
            ? Inertia::render('staff/passport-confirm', ['token' => $token])  // null: the page reads the fragment
            : Inertia::render('passport-signin', ['signedInAsPatient' => $user?->role === Role::Patient]);

        return $page->toResponse($request)->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
    }
}
