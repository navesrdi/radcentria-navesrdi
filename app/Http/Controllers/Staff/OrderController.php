<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Cases\CaseAccess;
use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Fhir\SiimFhirClient;
use App\Domain\Orders\OrderScenarios;
use App\Domain\Orders\OrderService;
use App\Domain\Workflow\WorkflowException;
use App\Domain\Workflow\WorkflowPolicy;
use App\Http\Controllers\Controller;
use App\Models\EvidenceSource;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Imaging Order Intelligence + Protocol Intelligence (staff, same institution and sandbox only). */
class OrderController extends Controller
{
    public function index(Request $request): Response
    {
        $u = $request->user();

        return Inertia::render('staff/orders', [
            'orders' => ImagingOrder::where('institution_id', $u->institution_id)
                ->where(fn ($q) => $u->sandbox_key === null ? $q->whereNull('sandbox_key') : $q->where('sandbox_key', $u->sandbox_key))
                // Linked orders follow the case's access policy (role + assignment).
                ->where(fn ($q) => $q->whereNull('imaging_case_id')->orWhereIn('imaging_case_id', CaseAccess::scopeVisible(ImagingCase::query(), $u)->select('id')))
                ->orderByDesc('id')->limit(50)->get()
                ->map(fn ($o) => ['id' => $o->id, 'reference' => $o->reference, 'source' => $o->source, 'status' => $o->status, 'scenario' => $o->scenario,
                    'requested' => $o->proposal['requested'] ?? null, 'createdAt' => $o->created_at->toIso8601String()]),
            'scenarios' => collect(OrderScenarios::ALL)->map(fn ($s, $k) => ['key' => $k, 'title' => __($s['title'])])->values(),
            'fixtures' => array_keys(OrderScenarios::fhirFixtures()),
            'policy' => WorkflowPolicy::forUser($u)->toArray(),
        ]);
    }

    public function store(Request $request, OrderService $svc): RedirectResponse
    {
        $u = $request->user();
        $d = $request->validate([
            'mode' => ['required', 'in:text,structured,scenario,fixture'],
            'text' => ['nullable', 'string', 'max:5000'],
            'scenario' => ['nullable', 'in:'.implode(',', array_keys(OrderScenarios::ALL))],
            'fixture' => ['nullable', 'string', 'max:64'],
            'structured' => ['nullable', 'array'],
            'structured.*' => ['nullable', 'string', 'max:300'],
        ]);
        $inst = $u->institution;
        $order = match ($d['mode']) {
            'scenario' => $svc->create($inst, $u->sandbox_key, $u, 'free_text', OrderScenarios::ALL[$d['scenario'] ?? 'E']['text'], scenario: $d['scenario'] ?? null),
            'fixture' => (function () use ($svc, $inst, $u, $d) {
                $sr = OrderScenarios::fhirFixtures()[$d['fixture'] ?? ''] ?? abort(404);
                $m = $svc->fromServiceRequest($sr, 'R5');

                return $svc->create($inst, $u->sandbox_key, $u, 'fhir_fixture', $m['text'], $sr, 'R5', status: $m['status']);
            })(),
            'structured' => $svc->create($inst, $u->sandbox_key, $u, 'structured', collect($d['structured'] ?? [])
                ->filter()->map(fn ($v, $k) => ucfirst(str_replace('_', ' ', $k)).': '.$v)->implode('. ')),
            default => $svc->create($inst, $u->sandbox_key, $u, 'free_text', (string) ($d['text'] ?? '')),
        };

        return redirect()->route('orders.show', $order)->with('success', __('Order received and interpreted. Review every field before relying on it.'));
    }

    /** Live FHIR ServiceRequest by id (SIIM, read-only). Non-active requests are never imported as active orders. */
    public function importLive(Request $request, OrderService $svc, SiimFhirClient $client): RedirectResponse
    {
        $u = $request->user();
        $d = $request->validate(['id' => ['required', 'string', 'regex:/^[A-Za-z0-9\-.]{1,64}$/']]);
        $r = $client->get('ServiceRequest/'.$d['id']);
        if (! $r['ok']) {
            return back()->with('error', __('Live read failed (:reason). Nothing was imported.', ['reason' => $r['reason']]));
        }
        try {
            $sr = $r['body'];
            if (($sr['id'] ?? null) !== $d['id']) {
                throw new WorkflowException(__('Not a valid FHIR ServiceRequest.'));
            }
            $m = $svc->fromServiceRequest($sr, 'R5');
        } catch (WorkflowException $e) {
            return back()->with('error', $e->getMessage());
        }
        $order = $svc->create($u->institution, $u->sandbox_key, $u, 'fhir_live', $m['text'], $sr, 'R5', status: $m['status']);

        return redirect()->route('orders.show', $order);
    }

    public function show(Request $request, ImagingOrder $order): Response
    {
        abort_unless(OrderService::canView($request->user(), $order), 403);
        $refs = collect($order->proposal['adaptations'] ?? [])->flatMap(fn ($a) => $a['refs'] ?? [])->unique()->values()->all();

        return Inertia::render('staff/order', [
            'order' => $order->only(['id', 'reference', 'source', 'fhir_version', 'scenario', 'raw_text', 'status', 'version', 'fields', 'proposal', 'history', 'case_review_required', 'case_review_reason'])
                + ['createdAt' => $order->created_at->toIso8601String(),
                    'linkedCase' => $order->imagingCase ? ['id' => $order->imagingCase->id, 'reference' => $order->imagingCase->reference, 'exam' => __($order->imagingCase->exam_name), 'patient' => $order->imagingCase->patient?->name] : null],
            // Cases this user may link the order to (same institution and sandbox, still open).
            'linkable' => $order->imaging_case_id ? [] : CaseAccess::scopeVisible(ImagingCase::query(), $request->user())
                ->where('sandbox_key', $order->sandbox_key)->whereNotIn('state', ['COMPLETE', 'CANCELED'])->with('patient')->latest('id')->limit(30)->get()
                ->map(fn ($c) => ['id' => $c->id, 'label' => $c->reference.' · '.$c->patient?->name.' · '.__($c->exam_name)])->values(),
            'sources' => EvidenceSource::whereIn('id', $refs)->get()->map(fn ($s) => EvidenceCatalog::card($s))->values(),
            'role' => $request->user()->role->value,
            'policy' => WorkflowPolicy::forUser($request->user())->toArray(),
        ]);
    }

    public function amend(Request $request, ImagingOrder $order, OrderService $svc): RedirectResponse
    {
        $d = $request->validate(['text' => ['required', 'string', 'max:5000'], 'version' => ['required', 'integer']]);
        $svc->amendText($order, $request->user(), $d['text'], (int) $d['version']);

        return back()->with('success', __('Requisition updated as a new version; the previous proposal no longer applies.'));
    }

    public function verify(Request $request, ImagingOrder $order, OrderService $svc): RedirectResponse
    {
        $d = $request->validate(['field' => ['required', 'string'], 'value' => ['nullable', 'string', 'max:300'], 'version' => ['required', 'integer']]);
        $svc->verifyField($order, $request->user(), $d['field'], $d['value'] ?? null, (int) $d['version']);

        return back()->with('success', __('Field verified and recorded with your name.'));
    }

    public function link(Request $request, ImagingOrder $order, OrderService $svc): RedirectResponse
    {
        $d = $request->validate(['case_id' => ['required', 'integer'], 'version' => ['required', 'integer']]);
        $case = ImagingCase::findOrFail($d['case_id']);
        abort_unless(CaseAccess::canView($request->user(), $case), 403);
        $svc->link($order, $request->user(), $case, (int) $d['version']);

        return back()->with('success', __('Order linked to case :ref.', ['ref' => $case->reference]));
    }

    public function caseReviewed(Request $request, ImagingOrder $order, OrderService $svc): RedirectResponse
    {
        $d = $request->validate(['note' => ['required', 'string', 'max:1000'], 'version' => ['required', 'integer']]);
        $svc->reviewCaseChange($order, $request->user(), $d['note'], (int) $d['version']);

        return back()->with('success', __('Order change reviewed. The case decision, if any, still needs to be renewed.'));
    }

    public function decide(Request $request, ImagingOrder $order, OrderService $svc): RedirectResponse
    {
        $d = $request->validate(['action' => ['required', 'string'], 'accepted' => ['nullable', 'array'], 'accepted.*' => ['string'], 'note' => ['nullable', 'string', 'max:1000'], 'version' => ['required', 'integer']]);
        $svc->decide($order, $request->user(), $d['action'], $d['accepted'] ?? [], (string) ($d['note'] ?? ''), (int) $d['version']);

        return back()->with('success', __('Decision recorded.'));
    }
}
