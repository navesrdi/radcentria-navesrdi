<?php

namespace App\Http\Controllers;

use App\Domain\AfterSign\AfterSignPresenter;
use App\Domain\AfterSign\AfterSignService;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Thin HTTP layer: validation here, authorization and state rules in AfterSignService. */
class AfterSignController extends Controller
{
    public function __construct(private readonly AfterSignService $service)
    {
        abort_unless(AfterSignService::enabled(), 404);
    }

    public function saveReport(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000'], 'status' => ['required', 'in:preliminary,final']]);
        $r = $this->service->saveReport($case, $request->user(), $data['body'], $data['status']);

        return back()->with('success', $r->status === 'final'
            ? "Report v{$r->version} signed (simulated). Draft recommendations were extracted for your review — nothing has been sent."
            : "Preliminary report v{$r->version} saved.");
    }

    public function amend(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000'], 'reason' => ['required', 'string', 'max:1000']]);
        $r = $this->service->amend($case, $request->user(), $data['body'], $data['reason']);

        return back()->with('success', "Amendment v{$r->version} signed. Earlier unsent items were superseded; communicated items are flagged for review.");
    }

    public function release(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $this->service->release($case, $request->user());

        return back()->with('success', 'Signed report released to the patient portal.');
    }

    public function extract(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $r = $this->service->runExtraction($case, $request->user());

        return back()->with('success', count($r['items']).' draft item(s) from '.($r['origin'] === 'ai' ? 'the AI' : 'deterministic rules').($r['note'] ? ' — '.$r['note'] : '').'. You can always add items manually.');
    }

    public function createItem(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(FollowupItem::KINDS))],
            'excerpt' => ['nullable', 'string', 'max:1000'],
            'recommendation' => ['required', 'string', 'max:2000'],
            'recipient' => ['required', 'in:referring_physician,patient,both'],
        ]);
        $this->service->createManual($case, $request->user(), $data);

        return back()->with('success', 'Item added as a draft awaiting review.');
    }

    public function transition(Request $request, FollowupItem $item, string $transition): RedirectResponse
    {
        Gate::authorize('view', $item->imagingCase);
        $user = $request->user();
        match ($transition) {
            'approve' => $this->service->approve($item, $user, $request->validate([
                'recipient' => ['required', 'in:referring_physician,patient,both'],
                'recommendation' => ['required', 'string', 'max:2000'],
                'patient_message' => ['nullable', 'string', 'max:1000'],
                'responsible_role' => ['required', 'string', 'max:60'],
                'due_date' => ['nullable', 'date', 'after_or_equal:today'],
            ])),
            'reject' => $this->service->reject($item, $user, (string) $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason']),
            'communicate' => $this->service->communicate($item, $user),
            'acknowledge-physician' => $this->service->acknowledgePhysician($item, $user),
            'acknowledge-patient' => $this->service->acknowledgePatient($item, $user),
            'resolve' => $this->service->resolve($item, $user, (string) $request->validate(['resolution' => ['required', 'string', 'max:1000']])['resolution']),
        };

        return back()->with('success', 'Done: '.str_replace('-', ' ', $transition).'.');
    }

    public function dashboard(Request $request, AfterSignPresenter $presenter): Response
    {
        return Inertia::render('staff/aftersign', $presenter->dashboard($request->user()));
    }
}
