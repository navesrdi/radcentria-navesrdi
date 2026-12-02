<?php

namespace App\Domain\Orders;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\FactService;
use App\Domain\Workflow\WorkflowException;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Imaging Order Intelligence: intake (structured, free text, FHIR ServiceRequest), interpretation with provenance,
 * professional verification, versioning and the Protocol Proposal workflow. The original requisition is never
 * overwritten (edits are new versions, the previous text stays in the history). Material changes invalidate the
 * previous proposal. Who may confirm a proposal follows the institution workflow:
 *  - physician-first: the radiologist confirms;
 *  - standing protocol: the technologist may confirm a proposal WITHOUT adaptations on an approved base protocol;
 *    adaptations, divergences and DRAFT bases go to the radiologist.
 * Confirming a proposal never authorizes acquisition: the case workflow and the clinical guard still decide.
 */
class OrderService
{
    public function __construct(private readonly OrderInterpreter $interpreter, private readonly ProtocolIntelligence $protocols) {}

    public static function canView(User $u, ImagingOrder $o): bool
    {
        return $u->role->isStaff() && $u->role !== Role::Admin && $u->institution_id === $o->institution_id && $u->sandbox_key === $o->sandbox_key;
    }

    public function create(Institution $inst, ?string $sandboxKey, User $by, string $source, string $text, ?array $resource = null, ?string $fhirVersion = null, ?string $scenario = null, string $status = 'received'): ImagingOrder
    {
        $text = mb_substr(trim($text), 0, 5000);
        if ($text === '') {
            throw new WorkflowException(__('The requisition is empty.'));
        }
        $order = ImagingOrder::create([
            'institution_id' => $inst->id, 'sandbox_key' => $sandboxKey, 'reference' => 'ORD-'.now()->format('ymd').'-'.strtoupper(Str::random(5)),
            'source' => $source, 'fhir_version' => $fhirVersion, 'scenario' => $scenario, 'raw_text' => $text, 'raw_resource' => $resource,
            'status' => $status, 'created_by' => $by->id, 'history' => [['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'received', 'version' => 1, 'note' => $source]],
        ]);
        AuditLogger::record('order.received', $by, null, [$order->reference, $source], institutionId: $inst->id);

        return $this->reinterpret($order, $by, 'interpreted');
    }

    /** Edit the requisition (new version; the previous text stays in the history) → re-interpret, invalidate proposal. */
    public function amendText(ImagingOrder $order, User $by, string $text, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);

        return DB::transaction(function () use ($order, $by, $text, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'requisition_amended', 'version' => $order->version + 1, 'previous_text' => $order->raw_text,
                'note' => ($order->proposal['status'] ?? null) === 'approved' ? 'previous approval invalidated' : null];
            $before = ImagingOrder::relevantSignature($order->fields);
            $order->update(['raw_text' => mb_substr(trim($text), 0, 5000), 'version' => $order->version + 1, 'history' => $hist]);
            $order = $this->reinterpret($order->refresh(), $by, 'reinterpreted');
            $this->flagCaseIfChanged($order, $by, $before);

            return $order->refresh();
        });
    }

    /**
     * Link an order to the imaging case it requests (same institution and sandbox). The order's documented exam must
     * match the case's modality and region; a mismatch is refused rather than silently reconciled.
     */
    public function link(ImagingOrder $order, User $by, ImagingCase $case, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);
        abort_unless($case->institution_id === $order->institution_id && $case->sandbox_key === $order->sandbox_key, 403);

        return DB::transaction(function () use ($order, $by, $case, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            if (in_array($order->status, ['cancelled'], true) || $case->state->isTerminal()) {
                throw new WorkflowException(__('A cancelled order or a closed case cannot be linked.'));
            }
            $f = $order->fields ?? [];
            $val = fn (string $k) => in_array($f[$k]['state'] ?? null, ['documented', 'verified'], true) ? $f[$k]['value'] : null;
            if ($val('modality') !== $case->modality || $val('body_region') !== $case->body_region) {
                throw new WorkflowException(__('The order (:o) does not match this case (:c): confirm the order fields or choose the right case.', [
                    'o' => ($val('modality') ?? '?').' · '.($val('body_region') ?? '?'), 'c' => $case->modality.' · '.$case->body_region,
                ]));
            }
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'linked_to_case', 'version' => $order->version, 'note' => $case->reference];
            $order->update(['imaging_case_id' => $case->id, 'history' => $hist]);
            AuditLogger::record('order.linked', $by, $case, [$order->reference]);

            return $order->refresh();
        });
    }

    /** A radiologist documents that a relevant change of a linked order was reviewed on the case. */
    public function reviewCaseChange(ImagingOrder $order, User $by, string $note, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);
        abort_unless($by->role === Role::Radiologist, 403);
        if (trim($note) === '') {
            throw new WorkflowException(__('Write what was reviewed.'));
        }

        return DB::transaction(function () use ($order, $by, $note, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            if (! $order->case_review_required) {
                throw new WorkflowException(__('No order change is waiting for review.'));
            }
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'case_change_reviewed', 'version' => $order->version, 'note' => mb_substr(trim($note), 0, 300)];
            $order->update(['case_review_required' => false, 'case_review_reason' => null, 'history' => $hist]);
            AuditLogger::record('order.change_reviewed', $by, $order->imagingCase, [$order->reference]);

            return $order->refresh();
        });
    }

    /** After an order change: if it is linked and the relevant interpretation changed, the case must be reviewed again. */
    private function flagCaseIfChanged(ImagingOrder $order, User $by, array $before): void
    {
        $after = ImagingOrder::relevantSignature($order->fields);
        if (! $order->imaging_case_id || $before === $after) {
            return;
        }
        $changed = implode(', ', array_keys(array_filter($after, fn ($v, $k) => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH)));
        $order->update(['case_review_required' => true, 'case_review_reason' => mb_substr($changed, 0, 200)]);
        $case = $order->imagingCase;
        if ($case && ! $case->state->isTerminal()) {
            app(FactService::class)->invalidateDecisionsIfNeeded($case->refresh(), $by, 'The linked imaging order changed after the decision ('.$changed.')');
            AuditLogger::record('order.case_review_required', $by, $case, [$order->reference, $changed]);
        }
    }

    /** A professional confirms or corrects one field (state "verified"); a material change invalidates the proposal. */
    public function verifyField(ImagingOrder $order, User $by, string $field, ?string $value, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);
        abort_unless(in_array($field, ['modality', 'body_region', 'laterality', 'contrast_requested', 'indication', 'priority'], true), 422);

        return DB::transaction(function () use ($order, $by, $field, $value, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            $fields = $order->fields ?? [];
            $before = $fields[$field]['value'] ?? null;
            $signatureBefore = ImagingOrder::relevantSignature($order->fields);
            $fields[$field] = ['value' => $value === '' ? null : $value, 'state' => $value === null || $value === '' ? 'unknown' : 'verified',
                'excerpt' => $fields[$field]['excerpt'] ?? null, 'verifiedBy' => $by->name, 'verifiedAt' => now()->toIso8601String()];
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'field_verified', 'version' => $order->version + 1, 'note' => $field.': '.($before ?? '—').' → '.($value ?? '—')];
            $order->update(['fields' => $fields, 'version' => $order->version + 1, 'history' => $hist]);

            $order = $this->refreshProposal($order->refresh(), $by, $before !== ($value ?: null));
            $this->flagCaseIfChanged($order, $by, $signatureBefore);

            return $order->refresh();
        });
    }

    /**
     * Professional decision on the proposal. $accepted: adaptation ids accepted one by one (none pre-accepted).
     * Actions: approve | reject | request_info | forward | clarify | cancel | suspend.
     */
    public function decide(ImagingOrder $order, User $by, string $action, array $accepted, string $note, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);
        if (trim($note) === '' && in_array($action, ['approve', 'reject', 'request_info', 'clarify', 'cancel', 'suspend'], true)) {
            throw new WorkflowException(__('A note is required.'));
        }

        return DB::transaction(function () use ($order, $by, $action, $accepted, $note, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            $p = $order->proposal ?? [];
            if (($p['orderVersion'] ?? null) !== $order->version) {
                throw new WorkflowException(__('This proposal belongs to an earlier version of the order. Review the new proposal.'));
            }
            if (in_array($order->status, ['cancelled', 'suspended'], true)) {
                throw new WorkflowException(__('This order is :status: it is not an active order.', ['status' => __($order->status)]));
            }
            $policy = WorkflowPolicy::forInstitution(Institution::find($order->institution_id), $order->sandbox_key);
            $adaptIds = array_column($p['adaptations'] ?? [], 'id');
            $accepted = array_values(array_intersect($adaptIds, $accepted));

            if ($action === 'approve') {
                if (! ($p['base']['selectable'] ?? false)) {
                    throw new WorkflowException(__('Only an approved institutional protocol can be confirmed. Forward to the radiologist or request information.'));
                }
                $isRad = $by->role === Role::Radiologist;
                $techAllowed = $by->role === Role::Technologist && $policy->protocolActor() === Role::Technologist && $accepted === [] && ($p['adaptations'] ?? []) === [];
                if (! $isRad && ! $techAllowed) {
                    throw new WorkflowException(__('This proposal needs the radiologist (physician-first workflow, adaptations or divergences are outside the technologist\'s standing protocol).'));
                }
            }
            $status = match ($action) {
                'approve' => 'protocol_confirmed',
                'reject' => 'review_required',
                'request_info', 'clarify' => 'needs_info',
                'forward' => 'review_required',
                'cancel' => 'cancelled',
                'suspend' => 'suspended',
                default => throw new WorkflowException(__('Unknown action.')),
            };
            foreach ($p['adaptations'] ?? [] as $i => $a) {
                $p['adaptations'][$i]['status'] = $action === 'approve' ? (in_array($a['id'], $accepted, true) ? 'accepted' : 'rejected') : $a['status'];
            }
            $p['status'] = match ($action) {
                'approve' => 'approved', 'reject' => 'rejected', 'forward' => 'forwarded', 'request_info', 'clarify' => 'needs_info', default => $p['status']
            };
            $p['decision'] = ['action' => $action, 'by' => $by->name, 'role' => $by->role->value, 'at' => now()->toIso8601String(), 'note' => mb_substr($note, 0, 1000), 'accepted' => $accepted];
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'proposal_'.$action, 'version' => $order->version, 'note' => mb_substr($note, 0, 300)];
            $order->update(['proposal' => $p, 'status' => $status, 'history' => $hist]);
            AuditLogger::record('order.'.$action, $by, null, [$order->reference], institutionId: $order->institution_id);

            return $order->refresh();
        });
    }

    /** FHIR ServiceRequest (R4 or R5, never mixed) → requisition text + status mapping. Non-active never becomes active. */
    public function fromServiceRequest(array $sr, string $version): array
    {
        if (($sr['resourceType'] ?? null) !== 'ServiceRequest' || ! is_string($sr['id'] ?? null) || ! preg_match('/^[A-Za-z0-9\-.]{1,64}$/', $sr['id'])) {
            throw new WorkflowException(__('Not a valid FHIR ServiceRequest.'));
        }
        if (! preg_match('#^Patient/[A-Za-z0-9\-.]{1,64}$#', (string) ($sr['subject']['reference'] ?? ''))) {
            throw new WorkflowException(__('The ServiceRequest is not linked to a Patient.'));
        }
        $txt = fn ($cc) => is_array($cc) ? ($cc['text'] ?? ($cc['coding'][0]['display'] ?? null)) : null;
        if ($version === 'R5') {
            $code = $txt($sr['code']['concept'] ?? null);
            $reasons = array_filter(array_map(fn ($r) => $txt($r['concept'] ?? null), $sr['reason'] ?? []));
            $body = array_filter(array_map(fn ($b) => $txt($b['concept'] ?? $b), $sr['bodyStructure'] ?? $sr['bodySite'] ?? []));
        } else {
            $code = $txt($sr['code'] ?? null);
            $reasons = array_filter(array_map($txt, $sr['reasonCode'] ?? []));
            $body = array_filter(array_map($txt, $sr['bodySite'] ?? []));
        }
        $notes = array_filter(array_map(fn ($n) => $n['text'] ?? null, $sr['note'] ?? []));
        $text = trim(implode('. ', array_filter([
            $code ? 'Requested: '.$code : null, $body ? 'Body site: '.implode(', ', $body) : null,
            $reasons ? 'Indication: '.implode('; ', $reasons) : null, ($sr['priority'] ?? null) ? 'Priority: '.$sr['priority'] : null,
            ($sr['requester']['display'] ?? null) ? 'Requested by: '.$sr['requester']['display'] : null, ...$notes,
        ])));
        $status = match ($sr['status'] ?? 'unknown') {
            'active' => 'received',
            'draft', 'on-hold' => 'suspended',
            default => 'cancelled', // revoked, completed, entered-in-error, unknown: never an active order
        };

        return ['text' => $text ?: 'ServiceRequest/'.$sr['id'], 'status' => $status, 'intent' => $sr['intent'] ?? null];
    }

    private function reinterpret(ImagingOrder $order, User $by, string $event): ImagingOrder
    {
        $fields = $this->interpreter->interpret((string) $order->raw_text);
        // Professional verifications survive re-interpretation only if the requisition still documents the same value.
        foreach ($order->fields ?? [] as $k => $old) {
            if (($old['state'] ?? null) === 'verified' && ($fields[$k]['value'] ?? null) === ($old['value'] ?? null)) {
                $fields[$k] = $old;
            }
        }
        $order->update(['fields' => $fields]);

        return $this->refreshProposal($order->refresh(), $by, true, $event);
    }

    private function refreshProposal(ImagingOrder $order, User $by, bool $material, string $event = 'proposal_refreshed'): ImagingOrder
    {
        if (! $material && ($order->proposal['orderVersion'] ?? null) === $order->version) {
            return $order;
        }
        $hist = $order->history ?? [];
        if ($order->proposal) {
            $hist[] = ['at' => now()->toIso8601String(), 'by' => 'system', 'event' => 'proposal_invalidated', 'version' => $order->version, 'note' => 'order changed: previous proposal ('.($order->proposal['status'] ?? '?').') no longer applies'];
        }
        $p = $this->protocols->propose($order);
        $status = in_array($order->status, ['cancelled', 'suspended'], true) ? $order->status
            : ($p['status'] === 'needs_info' ? 'needs_info' : ($p['base'] ? 'protocol_suggested' : 'review_required'));
        $hist[] = ['at' => now()->toIso8601String(), 'by' => 'system', 'event' => $event, 'version' => $order->version, 'note' => 'proposal: '.$p['status']];
        $order->update(['proposal' => $p, 'status' => $status, 'history' => $hist]);

        return $order->refresh();
    }

    private function lock(ImagingOrder $order, int $expectedVersion): ImagingOrder
    {
        $fresh = ImagingOrder::where('id', $order->id)->lockForUpdate()->firstOrFail();
        if ($fresh->version !== $expectedVersion) {
            throw WorkflowException::stale();
        }

        return $fresh;
    }

    private function authorize(ImagingOrder $order, User $by): void
    {
        abort_unless(self::canView($by, $order), 403);
    }
}
