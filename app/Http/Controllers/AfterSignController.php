<?php

namespace App\Http\Controllers;

use App\Domain\AfterSign\AfterSignPresenter;
use App\Domain\AfterSign\AfterSignService;
use App\Enums\Role;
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
    /** Publication-type actions carry the report version the professional actually saw: its id AND its number. */
    private const SEEN = ['report_version_id' => ['required', 'integer'], 'report_version' => ['required', 'integer']];

    private static function int(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    public function __construct(private readonly AfterSignService $service)
    {
        abort_unless(AfterSignService::enabled(), 404);
    }

    public function saveReport(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000'], 'status' => ['required', 'in:preliminary,final'],
            // The version on screen when the radiologist pressed save/sign (both null when there was no report yet).
            'report_version_id' => ['nullable', 'integer', 'required_with:report_version'], 'report_version' => ['nullable', 'integer', 'required_with:report_version_id']]);
        $r = $this->service->saveReport($case, $request->user(), $data['body'], $data['status'], self::int($data['report_version_id'] ?? null), self::int($data['report_version'] ?? null));

        return back()->with('success', $r->status === 'final'
            ? __('Report v:version signed (simulated). Draft recommendations were extracted for your review — nothing has been sent.', ['version' => $r->version])
            : __('Preliminary report v:version saved.', ['version' => $r->version]));
    }

    public function amend(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000'], 'reason' => ['required', 'string', 'max:1000']] + self::SEEN);
        $r = $this->service->amend($case, $request->user(), $data['body'], $data['reason'], (int) $data['report_version_id'], (int) $data['report_version']);

        return back()->with('success', __('Amendment v:version signed. Earlier unsent items were superseded; communicated items are flagged for review.', ['version' => $r->version]));
    }

    public function release(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $seen = $request->validate(self::SEEN);
        $this->service->release($case, $request->user(), (int) $seen['report_version_id'], (int) $seen['report_version']);

        return back()->with('success', __('Signed report released to the patient portal.'));
    }

    public function extract(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $r = $this->service->runExtraction($case, $request->user());

        return back()->with('success', __(':count draft item(s) from :origin. You can always add items manually.', [
            'count' => count($r['items']),
            'origin' => $r['origin'] === 'ai' ? __('Marie (AI)') : __('deterministic rules'),
        ]).($r['note'] ? ' '.__($r['note']) : ''));
    }

    /** R08: a radiologist explicitly confirms that the signed report they saw needs no follow-up (never automatic). */
    public function confirmNone(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        abort_unless($request->user()->role === Role::Radiologist, 403);
        $seen = $request->validate(self::SEEN);
        $this->service->confirmNoFollowup($case, $request->user(), (int) $seen['report_version_id'], (int) $seen['report_version']);

        return back()->with('success', __('Recorded: no follow-up needed for report v:version (your review).', ['version' => (int) $seen['report_version']]));
    }

    public function createItem(Request $request, ImagingCase $case): RedirectResponse
    {
        Gate::authorize('view', $case);
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(FollowupItem::KINDS))],
            'excerpt' => ['nullable', 'string', 'max:1000'],
            'recommendation' => ['required', 'string', 'max:2000'],
            'recipient' => ['required', 'in:referring_physician,patient,both'],
        ] + self::SEEN); // the signed version the draft was written against: stale -> 409, nothing created
        $this->service->createManual($case, $request->user(), $data, (int) $data['report_version_id'], (int) $data['report_version']);

        return back()->with('success', __('Item added as a draft awaiting review.'));
    }

    public function transition(Request $request, FollowupItem $item, string $transition): RedirectResponse
    {
        Gate::authorize('view', $item->imagingCase);
        $user = $request->user();
        // Approve and send are bound to the report version the item was shown with (stale → 409, repeat → no-op).
        $seen = in_array($transition, ['approve', 'communicate'], true) ? $request->validate(self::SEEN) : [];
        match ($transition) {
            'approve' => $this->service->approve($item, $user, $request->validate([
                'recipient' => ['required', 'in:referring_physician,patient,both'],
                'recommendation' => ['required', 'string', 'max:2000'],
                'patient_message' => ['nullable', 'string', 'max:1000'],
                'responsible_role' => ['required', 'string', 'max:60'],
                'due_date' => ['nullable', 'date', 'after_or_equal:today'],
            ]), (int) $seen['report_version_id'], (int) $seen['report_version']),
            'reject' => $this->service->reject($item, $user, (string) $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason']),
            'communicate' => $this->service->communicate($item, $user, (int) $seen['report_version_id'], (int) $seen['report_version']),
            'acknowledge-physician' => $this->service->acknowledgePhysician($item, $user),
            'acknowledge-patient' => $this->service->acknowledgePatient($item, $user),
            'resolve' => $this->service->resolve($item, $user, (string) $request->validate(['resolution' => ['required', 'string', 'max:1000']])['resolution']),
        };

        return back()->with('success', __('Done: :action.', ['action' => __(str_replace('-', ' ', $transition))]));
    }

    public function dashboard(Request $request, AfterSignPresenter $presenter): Response
    {
        return Inertia::render('staff/aftersign', $presenter->dashboard($request->user()));
    }
}
