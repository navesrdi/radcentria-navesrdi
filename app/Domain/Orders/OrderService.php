<?php

namespace App\Domain\Orders;

use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\CaseAccess;
use App\Domain\Cases\FactService;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\WorkflowException;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Institution;
use App\Models\Protocol;
use App\Models\User;
use App\Support\Tx;
use Illuminate\Support\Str;

/**
 * Imaging Order Intelligence: intake (structured, free text, FHIR ServiceRequest), interpretation with provenance,
 * professional verification, versioning and the Protocol Proposal workflow. The original requisition is never
 * overwritten (edits are new versions, the previous text stays in the history). Material changes invalidate the
 * previous proposal. Radiologist-led (single RadCentria workflow): only the radiologist confirms a protocol proposal;
 * the technologist can read it, forward it or request information.
 * Confirming a proposal never authorizes acquisition: the case workflow and the clinical guard still decide.
 */
class OrderService
{
    public function __construct(private readonly OrderInterpreter $interpreter, private readonly ProtocolIntelligence $protocols) {}

    /**
     * Same access policy as the case: staff of the same institution and sandbox; once an order is linked to a case,
     * only staff who may see THAT case (role + assignment, CaseAccess) may read or act on the order.
     */
    public static function canView(User $u, ImagingOrder $o): bool
    {
        if (! $u->role->isStaff() || $u->role === Role::Admin || $u->institution_id !== $o->institution_id || $u->sandbox_key !== $o->sandbox_key) {
            return false;
        }
        $case = $o->imaging_case_id ? ImagingCase::find($o->imaging_case_id) : null;

        return $case === null || CaseAccess::canView($u, $case);
    }

    public function create(Institution $inst, ?string $sandboxKey, User $by, string $source, string $text, ?array $resource = null, ?string $fhirVersion = null, ?string $scenario = null, string $status = 'received', ?string $intent = null): ImagingOrder
    {
        // A FHIR request that is not an operational order (proposal, plan, directive, option, or no intent) is kept for
        // reference only: it can never be linked to a case or confirmed.
        if ($resource !== null) {
            $intent ??= is_string($resource['intent'] ?? null) ? $resource['intent'] : null;
            if (! in_array($intent, OrderCaseCheck::OPERATIONAL_INTENTS, true)) {
                $status = 'not_actionable';
            }
        }
        $text = mb_substr(trim($text), 0, 5000);
        if ($text === '') {
            throw new WorkflowException(__('The requisition is empty.'));
        }
        $order = ImagingOrder::create([
            'institution_id' => $inst->id, 'sandbox_key' => $sandboxKey, 'reference' => 'ORD-'.now()->format('ymd').'-'.strtoupper(Str::random(5)),
            'source' => $source, 'fhir_version' => $fhirVersion, 'scenario' => $scenario, 'raw_text' => $text, 'raw_resource' => $resource,
            'status' => $status, 'fhir_intent' => $resource !== null ? mb_substr((string) $intent, 0, 24) : null, 'created_by' => $by->id,
            'history' => [['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'received', 'version' => 1, 'note' => $source.($status === 'not_actionable' ? ' · FHIR intent "'.$intent.'": not an operational order' : '')]],
        ]);
        AuditLogger::record('order.received', $by, null, [$order->reference, $source], institutionId: $inst->id);

        return $this->reinterpret($order, $by, 'interpreted');
    }

    /** Edit the requisition (new version; the previous text stays in the history) → re-interpret, invalidate proposal. */
    public function amendText(ImagingOrder $order, User $by, string $text, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);

        return Tx::run(function () use ($order, $by, $text, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'requisition_amended', 'version' => $order->version + 1, 'previous_text' => $order->raw_text,
                'note' => ($order->proposal['status'] ?? null) === 'approved' ? 'previous approval invalidated' : null];
            $before = ImagingOrder::relevantSignature($order->fields);
            $order = $this->bump($order, ['raw_text' => mb_substr(trim($text), 0, 5000), 'history' => $hist]);
            $order = $this->reinterpret($order, $by, 'reinterpreted');
            $this->flagCaseIfChanged($order, $by, $before);

            return $order->refresh();
        });
    }

    /**
     * Link an order to the imaging case it requests (same institution and sandbox). The order must be active and
     * compatible with the case and its current plan (patient, modality, region, laterality, contrast — see
     * OrderCaseCheck); a mismatch is refused rather than silently reconciled. Linking records the reconciled content,
     * so any later relevant change blocks the case until a radiologist reconciles it again.
     */
    public function link(ImagingOrder $order, User $by, ImagingCase $case, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);
        abort_unless($case->institution_id === $order->institution_id && $case->sandbox_key === $order->sandbox_key, 403);

        return Tx::run(function () use ($order, $by, $case, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            $case = ImagingCase::findOrFail($case->id);
            if (in_array($order->status, OrderCaseCheck::INACTIVE, true) || $case->state->isTerminal()) {
                throw new WorkflowException(__('A cancelled, suspended or non-operational order, or a closed case, cannot be linked.'));
            }
            if ($order->imaging_case_id && $order->imaging_case_id !== $case->id) {
                throw new WorkflowException(__('This order is already linked to another case.'));
            }
            if ((int) $order->imaging_case_id === (int) $case->id) {
                return $order; // idempotent: re-linking the same order to the same case changes nothing
            }
            $protocol = $case->protocol_id ? Protocol::where('id', $case->protocol_id)->where('institution_id', $case->institution_id)->first() : null;
            if ($problems = OrderCaseCheck::problems($order, $case, $protocol, contradictionsOnly: true)) {
                throw new WorkflowException(__('The order does not match this case: :problems Confirm the order fields or choose the right case.', ['problems' => implode(' ', $problems)]));
            }
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'linked_to_case', 'version' => $order->version + 1, 'note' => $case->reference.' (patient, exam and contrast checked; reconciled at link)'];
            $order = $this->bump($order, ['imaging_case_id' => $case->id, 'history' => $hist, 'linked_at' => now()] + $this->reconciliation($order, $by, $order->version + 1));
            AuditLogger::record('order.linked', $by, $case, [$order->reference]);

            // A new order linked AFTER a radiologist authorization is a material change: the dependent decision becomes
            // outdated (case to HOLD when it was progressing) and the radiologist reviews the plan against this order.
            $authorized = $case->decisions()->where('is_stale', false)->latest('id')->first();
            if ($authorized && $authorized->decision->permitsAcquisition()) {
                app(FactService::class)->invalidateDecisionsIfNeeded($case->refresh(), $by, 'A new imaging order was linked after the authorization');
                $case->refresh();
                ImagingCase::where('id', $case->id)->where('version', $case->version)->update(['version' => $case->version + 1, 'updated_at' => now()]);
                $order->update(['material_case_version' => $case->version + 1]);
                AuditLogger::record('order.case_review_required', $by, $case->refresh(), [$order->reference, 'linked after authorization']);
            }

            return $order;
        });
    }

    /**
     * Explicit reconciliation by a radiologist after a relevant change of a linked order. It records that the CURRENT
     * order content was reviewed against the case plan. It never approves an incompatible plan: while the order and the
     * plan disagree (e.g. the order now says "no contrast" and the protocol uses contrast) it is refused, and the plan
     * must be changed through a documented protocol decision on the case (or the order amended) first.
     */
    public function reviewCaseChange(ImagingOrder $order, User $by, string $note, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);
        abort_unless($by->role === Role::Radiologist, 403);
        if (trim($note) === '') {
            throw new WorkflowException(__('Write what was reviewed.'));
        }

        return Tx::run(function () use ($order, $by, $note, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            $case = $order->imagingCase;
            if (! $case) {
                throw new WorkflowException(__('This order is not linked to a case.'));
            }
            if (! $order->case_review_required && ! $order->driftedSinceReconciliation()) {
                throw new WorkflowException(__('No order change is waiting for review.'));
            }
            if ($problems = app(ClinicalGuard::class)->orderProblems($order, $case)) {
                throw new WorkflowException(__('The order still disagrees with the case plan: :problems Acknowledging the change cannot approve an incompatible plan: amend the order or record a protocol decision on the case first.', ['problems' => implode(' ', $problems)]));
            }
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'case_change_reviewed', 'version' => $order->version + 1, 'note' => mb_substr(trim($note), 0, 300).' (reconciled with the case plan)'];
            $order = $this->bump($order, ['case_review_required' => false, 'case_review_reason' => null, 'history' => $hist] + $this->reconciliation($order, $by, $order->version + 1));
            AuditLogger::record('order.change_reviewed', $by, $case, [$order->reference]);

            return $order;
        });
    }

    /** What a reconciliation stores: the relevant content reviewed, the order version, who and when. */
    private function reconciliation(ImagingOrder $order, User $by, int $version): array
    {
        return ['reconciled_signature' => ImagingOrder::relevantSignature($order->fields), 'reconciled_version' => $version,
            'reconciled_revision' => (int) $order->material_revision,
            'reconciled_at' => now(), 'reconciled_by' => mb_substr($by->name.' ('.$by->role->value.')', 0, 120)];
    }

    /** After an order change: if it is linked and the relevant interpretation changed, the case must be reviewed again. */
    private function flagCaseIfChanged(ImagingOrder $order, User $by, array $before): void
    {
        $after = ImagingOrder::relevantSignature($order->fields);
        if (! $order->imaging_case_id || $before === $after) {
            return;
        }
        $changed = implode(', ', array_keys(array_filter($after, fn ($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH)));
        $this->markMaterialChange($order, $by, $changed);
    }

    /**
     * A material change of a linked order (content or an operational status lost): monotonic revision + 1, review
     * required, decisions stale (case on hold when it was ready), and the case version is bumped and recorded so that
     * anything documented before the change (decision, consent) is recognized as older by version, not by clock.
     */
    private function markMaterialChange(ImagingOrder $order, User $by, string $what): void
    {
        $order->update([
            'case_review_required' => true, 'case_review_reason' => mb_substr($what, 0, 200), 'material_changed_at' => now(),
            'material_revision' => (int) $order->material_revision + 1,
        ]);
        $case = $order->imagingCase;
        if (! $case || $case->state->isTerminal()) {
            return;
        }
        app(FactService::class)->invalidateDecisionsIfNeeded($case->refresh(), $by, 'The linked imaging order changed ('.$what.')');
        $case->refresh();
        ImagingCase::where('id', $case->id)->where('version', $case->version)->update(['version' => $case->version + 1, 'updated_at' => now()]);
        $order->update(['material_case_version' => $case->version + 1]);
        AuditLogger::record('order.case_review_required', $by, $case->refresh(), [$order->reference, $what]);
    }

    /** A professional confirms or corrects one field (state "verified"); a material change invalidates the proposal. */
    public function verifyField(ImagingOrder $order, User $by, string $field, ?string $value, int $expectedVersion): ImagingOrder
    {
        $this->authorize($order, $by);
        abort_unless(in_array($field, ['modality', 'body_region', 'laterality', 'contrast_requested', 'indication', 'priority'], true), 422);

        return Tx::run(function () use ($order, $by, $field, $value, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            $fields = $order->fields ?? [];
            $before = $fields[$field]['value'] ?? null;
            $signatureBefore = ImagingOrder::relevantSignature($order->fields);
            $fields[$field] = ['value' => $value === '' ? null : $value, 'state' => $value === null || $value === '' ? 'unknown' : 'verified',
                'excerpt' => $fields[$field]['excerpt'] ?? null, 'verifiedBy' => $by->name, 'verifiedAt' => now()->toIso8601String()];
            $hist = $order->history ?? [];
            $hist[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'event' => 'field_verified', 'version' => $order->version + 1, 'note' => $field.': '.($before ?? '—').' → '.($value ?? '—')];
            $order = $this->bump($order, ['fields' => $fields, 'history' => $hist]);

            $order = $this->refreshProposal($order, $by, $before !== ($value ?: null));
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

        return Tx::run(function () use ($order, $by, $action, $accepted, $note, $expectedVersion) {
            $order = $this->lock($order, $expectedVersion);
            $p = $order->proposal ?? [];
            if (($p['orderVersion'] ?? null) !== $order->version) {
                throw new WorkflowException(__('This proposal belongs to an earlier version of the order. Review the new proposal.'));
            }
            if (in_array($order->status, OrderCaseCheck::INACTIVE, true)) {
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
                    throw new WorkflowException(__('Only the radiologist can confirm a protocol proposal. Forward it to the radiologist or request information.'));
                }
                // The stored proposal is only what was shown: the CURRENT catalog and order are revalidated here.
                if ($problem = $this->approvalProblem($order, $p, standing: ! $isRad)) {
                    throw new WorkflowException($problem);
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
            $hist[count($hist) - 1]['version'] = $order->version + 1;
            if (in_array($status, OrderCaseCheck::INACTIVE, true) && $order->imaging_case_id) {
                $hist[] = ['at' => now()->toIso8601String(), 'by' => 'system', 'event' => 'case_authorizations_invalidated', 'version' => $order->version + 1, 'note' => 'order '.$status.': the linked case cannot rely on it'];
            }
            // Compare-and-swap: a second decision based on the same version is rejected (never a silent overwrite).
            $wasOperational = in_array($order->status, OrderCaseCheck::OPERATIONAL_STATUSES, true);
            $order = $this->bump($order, ['proposal' => $p, 'status' => $status, 'history' => $hist]);
            AuditLogger::record('order.'.$action, $by, null, [$order->reference], institutionId: $order->institution_id);
            // Losing the operational status (cancelled, suspended, information requested, back to review) invalidates
            // what depended on the order: decision stale, ready case on hold, revision + 1; readiness is recalculated.
            if ($order->imaging_case_id && ! in_array($status, OrderCaseCheck::OPERATIONAL_STATUSES, true) && ($wasOperational || in_array($status, OrderCaseCheck::INACTIVE, true))) {
                $this->markMaterialChange($order, $by, 'order '.$status);
                AuditLogger::record('order.case_authorizations_invalidated', $by, $order->imagingCase, [$order->reference, $status]);
            }

            return $order;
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
        $status = in_array($order->status, OrderCaseCheck::INACTIVE, true) ? $order->status
            : ($p['status'] === 'needs_info' ? 'needs_info' : ($p['base'] ? 'protocol_suggested' : 'review_required'));
        $hist[] = ['at' => now()->toIso8601String(), 'by' => 'system', 'event' => $event, 'version' => $order->version, 'note' => 'proposal: '.$p['status']];
        $order->update(['proposal' => $p, 'status' => $status, 'history' => $hist]);

        return $order->refresh();
    }

    /**
     * Revalidates an approval against the CURRENT catalog and order, inside the transaction: the protocol must exist in
     * this institution, be APPROVED (not DRAFT, inactive or retired), match the order's modality, region and stated
     * contrast and belong to the current order version.
     * Missing or conflicting essential data (including contrast not stated) blocks confirmation until clarified.
     */
    private function approvalProblem(ImagingOrder $order, array $p, bool $standing): ?string
    {
        if (($p['orderVersion'] ?? null) !== $order->version) {
            return __('This proposal belongs to an earlier version of the order. Review the new proposal.');
        }
        $f = $order->fields ?? [];
        if ($missing = array_merge(OrderInterpreter::missing($f), OrderInterpreter::conflicts($f))) {
            return __('Essential information is missing or conflicting (:fields): clarify before confirming.', ['fields' => implode(', ', array_map(fn ($k) => __(str_replace('_', ' ', $k)), $missing))]);
        }
        $protocol = Protocol::where('id', (int) ($p['base']['protocolId'] ?? 0))->where('institution_id', $order->institution_id)->first();
        if (! $protocol) {
            return __('The proposed protocol is not in this institution\'s current catalog.');
        }
        if (! $protocol->isActive()) {
            return __('Protocol :code is now :status in the catalog: it cannot be confirmed. Review the current proposal.', ['code' => $protocol->code, 'status' => $protocol->status]);
        }
        $modality = OrderCaseCheck::value($order, 'modality');
        $region = OrderCaseCheck::value($order, 'body_region');
        if ($protocol->modality !== $modality || strcasecmp((string) $protocol->body_region, (string) $region) !== 0) {
            return __('Protocol :code (:pm · :pr) does not match the order (:om · :or).', ['code' => $protocol->code, 'pm' => $protocol->modality, 'pr' => $protocol->body_region, 'om' => $modality ?? '?', 'or' => $region ?? '?']);
        }
        $contrast = OrderCaseCheck::value($order, 'contrast_requested');
        if ($contrast === null) {
            return __('The order does not state whether contrast is requested: verify the contrast field with the requester before confirming.');
        }
        if (! OrderCaseCheck::contrastMatches($contrast, $protocol->contrast)) {
            return __('Protocol :code uses :p, but the order states :o.', ['code' => $protocol->code, 'p' => OrderCaseCheck::contrastLabel($protocol->contrast), 'o' => OrderCaseCheck::orderContrastLabel($contrast)]);
        }
        if ($standing && ! $protocol->standing_eligible) {
            return __('This protocol is not eligible for standing-order selection.');
        }

        return null;
    }

    /**
     * Conditional update (compare-and-swap on the version): applies only if nobody changed the order since it was read
     * in this transaction; otherwise the change is refused as stale. A proposal that was current stays current.
     */
    private function bump(ImagingOrder $order, array $attrs): ImagingOrder
    {
        $old = $order->version;
        $proposal = array_key_exists('proposal', $attrs) ? $attrs['proposal'] : $order->proposal;
        if (is_array($proposal) && ($proposal['orderVersion'] ?? null) === $old) {
            $proposal['orderVersion'] = $old + 1;
            $attrs['proposal'] = $proposal;
        }
        $order->fill($attrs + ['version' => $old + 1]);
        $dirty = $order->getDirty();
        $dirty['updated_at'] = now()->format('Y-m-d H:i:s');
        if (ImagingOrder::where('id', $order->id)->where('version', $old)->toBase()->update($dirty) !== 1) {
            throw WorkflowException::stale();
        }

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
