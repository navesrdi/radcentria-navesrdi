<?php

namespace App\Domain\Workflow;

use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Orders\OrderCaseCheck;
use App\Domain\Protocols\ExamCatalog;
use App\Domain\Safety\UrgencyService;
use App\Enums\Role;
use App\Domain\Screening\ScreeningEngine;
use App\Models\ClinicianDecision;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\MriImplant;
use App\Models\Protocol;
use App\Models\User;

/**
 * Centralized, server-side clinical guard. Every permissive transition (protocol selection, decision
 * acknowledgment, safety check, acquisition, closing) asks this class first.
 *
 * Sprint 5: findings are evaluated ONE BY ONE. A favorable aggregate status never hides a blocking finding.
 * A finding is resolved only by an explicit radiologist decision (approve / modify protocol) that:
 *  - is the latest decision and is not stale;
 *  - explicitly reviewed THAT finding (rule id recorded on the decision);
 *  - was made against the same safety facts (fingerprint) and the same pinned policy version.
 * A routine protocol assignment never resolves a finding. Urgent findings and findings marked
 * resolution = "verification" (e.g. MR implant verification) are never resolved by a decision.
 */
class ClinicalGuard
{
    public function __construct(private readonly ScreeningEngine $screening, private readonly UrgencyService $urgency) {}

    public function urgentBlocker(ImagingCase $case): ?string
    {
        return $this->urgency->isActive($case)
            ? __('Active urgent alert: a nurse or radiologist must assess the patient and resolve the alert first. Routine actions cannot clear it.')
            : null;
    }

    /** The latest decision if it is an explicit, non-stale exception decision (approve / modify). */
    public function resolvingDecision(ImagingCase $case): ?ClinicianDecision
    {
        $d = $case->decisions()->latest('id')->first();

        return $d && ! $d->is_stale && $d->decision->resolvesException() ? $d : null;
    }

    /** Fingerprint of the current safety facts (values, units, lab dates). Any change invalidates bound decisions. */
    public static function factsFingerprint(ImagingCase $case): string
    {
        $facts = collect(app(FactService::class)->current($case))
            ->filter(fn ($f) => FactCatalog::isSafety($f->key))
            ->map(fn ($f) => [$f->value, $f->unit, $f->observed_on?->toDateString()])
            ->sortKeys()->all();
        // MRI: implant records (each revision and verification) are safety facts too.
        $implants = MriImplant::where('imaging_case_id', $case->id)->where('status', 'active')->orderBy('record_no')
            ->get(['record_no', 'revision', 'verification', 'recorded_status'])->toArray();

        return hash('sha256', json_encode([$facts, $implants]));
    }

    /** Does this decision explicitly cover this finding under the current facts and pinned policy? */
    public function decisionCovers(?ClinicianDecision $d, array $finding, ImagingCase $case): bool
    {
        if (! $d || ($finding['resolution'] ?? 'decision') !== 'decision' || ($finding['outcome'] ?? null) === 'URGENT_HANDOFF') {
            return false;
        }
        // Legacy decisions (before Sprint 5) carry no binding: they cover nothing new, so a re-review is required.
        $reviewed = $d->reviewed_findings;
        if (! is_array($reviewed) || ! in_array($finding['key'] ?? $finding['ruleId'], $reviewed, true)) {
            return false;
        }
        if ($d->facts_fingerprint !== null && $d->facts_fingerprint !== self::factsFingerprint($case)) {
            return false;
        }
        if ($d->policy_version !== null && (int) $d->policy_version !== (int) $case->policy_version) {
            return false;
        }

        return true;
    }

    /**
     * Every blocking finding that is not explicitly resolved, each evaluated on its own.
     *
     * @return list<array> findings (as produced by the screening engine)
     */
    public function unresolvedFindings(ImagingCase $case, ?array $result = null): array
    {
        $result ??= $this->screening->evaluate($case);
        $policy = WorkflowPolicy::for($case);
        $decision = $this->resolvingDecision($case);

        return array_values(array_filter(
            $result['findings'],
            fn ($f) => $policy->findingNeedsResolution($f) && ! $this->decisionCovers($decision, $f, $case),
        ));
    }

    /** Rule ids a radiologist decision would review now (every finding that needs resolution by a decision). */
    public function reviewableFindingIds(ImagingCase $case, ?array $result = null): array
    {
        $result ??= $this->screening->evaluate($case);
        $policy = WorkflowPolicy::for($case);

        return array_values(array_map(fn ($f) => $f['key'] ?? $f['ruleId'], array_filter(
            $result['findings'],
            fn ($f) => $policy->findingNeedsResolution($f) && ($f['resolution'] ?? 'decision') === 'decision' && $f['outcome'] !== 'URGENT_HANDOFF',
        )));
    }

    /** One reason per unresolved finding (empty = no clinical exception left). */
    public function exceptionBlockers(ImagingCase $case, ?array $result = null): array
    {
        return array_map(function ($f) {
            $prefix = match (true) {
                $f['outcome'] === 'URGENT_HANDOFF' => __('Urgent handoff: the routine path cannot continue.'),
                ($f['resolution'] ?? 'decision') === 'verification' => __('Needs documented verification by authorized staff (a decision alone does not resolve it):'),
                $f['outcome'] === 'OUT_OF_SCOPE' => __('Outside the rule set: a radiologist must record an explicit decision:'),
                $f['outcome'] === 'INFORMATION_REQUIRED' => __('Information required (unknown or missing data is never assumed negative):'),
                default => __('Needs an explicit radiologist decision (a routine protocol assignment does not resolve it):'),
            };

            return trim($prefix.' '.$f['message']).' ['.$f['ruleId'].']';
        }, $this->unresolvedFindings($case, $result));
    }

    /** Backward-compatible single string (first unresolved finding), or null. */
    public function exceptionBlocker(ImagingCase $case, ?array $result = null): ?string
    {
        return $this->exceptionBlockers($case, $result)[0] ?? null;
    }

    /** Reason when the case's protocol is missing, inactive or incompatible with the order. */
    public function protocolBlocker(ImagingCase $case): ?string
    {
        $p = $case->protocol_id ? Protocol::where('id', $case->protocol_id)->where('institution_id', $case->institution_id)->first() : null;
        if (! $p || ! $p->isActive()) {
            return __('An active approved protocol from this institution is required.');
        }
        // A contrast change is acceptable only when it came from a radiologist's non-stale "modify protocol" decision.
        $d = $this->resolvingDecision($case);
        $modified = $d && $d->decision === DecisionType::ModifyProtocol && (int) $d->protocol_id === (int) $p->id;

        return ExamCatalog::incompatibility($case, $p, allowContrastChange: $modified);
    }

    /**
     * R04: when the institution requires consent, acquisition needs a documented decision by staff that is "given"
     * and recorded after the latest radiologist decision (a material change makes an older consent outdated).
     * Refusal and withdrawal block. Reading educational material is never consent.
     */
    public function consentBlocker(ImagingCase $case): ?string
    {
        if (! (WorkflowPolicy::for($case)->settings['consent_required'] ?? false)) {
            return null;
        }
        $fact = app(FactService::class)->current($case)['consent_status'] ?? null;
        if (! $fact) {
            return __('Consent required by institutional policy: no documented consent decision yet.');
        }
        if ($fact->value !== 'given') {
            return __('Consent :status: acquisition cannot proceed.', ['status' => __($fact->value)]);
        }
        // Monotonic case versions, never clock time: two events in the same second stay ordered.
        $lastDecision = $case->decisions()->where('is_stale', false)->latest('id')->first();
        if ($lastDecision && (int) $fact->case_version <= (int) $lastDecision->case_version) {
            return __('Consent was documented before the latest protocol decision: confirm it again.');
        }
        // A material change of the linked order (exam, side, contrast, indication, status) also makes an older consent outdated.
        $orderChange = (int) ImagingOrder::where('imaging_case_id', $case->id)->max('material_case_version');
        if ($orderChange > 0 && (int) $fact->case_version <= $orderChange) {
            return __('The linked imaging order changed after consent was documented: confirm consent again for the current plan.');
        }

        return null;
    }

    /**
     * Every reason the case's linked imaging order(s) cannot support the current plan, evaluated on the current state:
     * inactive (cancelled / suspended / not an operational order), incompatible with the case or the current protocol
     * (patient, institution, modality, region, laterality, contrast), or changed since it was explicitly reconciled. A
     * cancelled or suspended order stops blocking only when a newer, active, reconciled order is linked to the case.
     *
     * @return list<string>
     */
    public function orderBlockers(ImagingCase $case): array
    {
        $orders = ImagingOrder::where('imaging_case_id', $case->id)->orderBy('id')->get();
        if ($orders->isEmpty()) {
            return [];
        }
        $out = [];
        foreach ($orders as $o) {
            $inactive = in_array($o->status, OrderCaseCheck::INACTIVE, true);
            $newer = fn ($n) => ((($n->linked_at ?? $n->created_at) <=> ($o->linked_at ?? $o->created_at)) ?: ($n->id <=> $o->id)) > 0;
            if ($inactive && $orders->contains(fn ($n) => $newer($n)
                && ! in_array($n->status, OrderCaseCheck::INACTIVE, true) && ! $n->driftedSinceReconciliation())) {
                continue; // superseded by a newer active order (history kept on both)
            }
            foreach ($this->orderProblems($o, $case) as $p) {
                $out[] = __('Linked order :ref: :problem', ['ref' => $o->reference, 'problem' => $p]);
            }
            if (! $inactive && $o->driftedSinceReconciliation()) {
                $out[] = __('The linked imaging order :ref changed (:what): a radiologist must reconcile the order with the case plan before the case can progress.', [
                    'ref' => $o->reference, 'what' => $o->case_review_reason ?: implode(', ', array_keys(array_diff_assoc(ImagingOrder::relevantSignature($o->fields), (array) $o->reconciled_signature))),
                ]);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Problems of one order against the case and its CURRENT protocol. A contrast divergence is acceptable only
     * through a radiologist's non-stale "modify protocol" decision on the current protocol, made after the order's
     * latest material change (or after it was linked).
     *
     * @return list<string>
     */
    public function orderProblems(ImagingOrder $o, ImagingCase $case): array
    {
        $protocol = $case->protocol_id ? Protocol::where('id', $case->protocol_id)->where('institution_id', $case->institution_id)->first() : null;
        $decision = $this->resolvingDecision($case);
        $changedAt = $o->material_changed_at ?? $o->linked_at;
        $accepted = $decision && $decision->decision === DecisionType::ModifyProtocol && $protocol && (int) $decision->protocol_id === (int) $protocol->id
            && $changedAt && $decision->created_at?->gte($changedAt);

        return OrderCaseCheck::problems($o, $case, $protocol, $accepted);
    }

    /** Backward-compatible: the first order blocker, or null. */
    public function orderChangeBlocker(ImagingCase $case): ?string
    {
        return $this->orderBlockers($case)[0] ?? null;
    }

    /**
     * Radiologist-led (D83/D87): safety verification and acquisition require a CURRENT radiologist authorization —
     * the latest decision, not stale, permitting acquisition (assign / approve / modify), recorded by a radiologist of
     * the case's institution for the case's patient and CURRENT protocol, under the same safety facts and pinned
     * policy version, and made at or after the latest material change of any linked order. Legacy cases (e.g. a
     * technologist-selected protocol or a decision without bindings) do not pass: the technologist escalates and the
     * radiologist reviews; history is never deleted.
     */
    public function authorizationBlocker(ImagingCase $case): ?string
    {
        $message = __('No current radiologist authorization for this protocol (it is missing, outdated by a change of the order, safety facts or policy, or predates radiologist authorization). Escalate to the radiologist for review.');
        $d = $case->decisions()->latest('id')->first();
        if (! $d || $d->is_stale || ! $d->decision->permitsAcquisition()) {
            return $message;
        }
        $reviewer = User::find($d->reviewer_id);
        if (! $reviewer || $reviewer->role !== Role::Radiologist || (int) $reviewer->institution_id !== (int) $case->institution_id) {
            return $message;
        }
        if (! $case->protocol_id || (int) $d->protocol_id !== (int) $case->protocol_id) {
            return $message;
        }
        if ($d->facts_fingerprint === null || $d->facts_fingerprint !== self::factsFingerprint($case)) {
            return $message;
        }
        if ($d->policy_version !== null && (int) $d->policy_version !== (int) $case->policy_version) {
            return $message;
        }
        $orderChange = (int) ImagingOrder::where('imaging_case_id', $case->id)->max('material_case_version');
        if ($orderChange > 0 && (int) $d->case_version < $orderChange) {
            return $message;
        }

        return null;
    }

    /** @return list<string> every reason progression toward acquisition is blocked (empty = clear). */
    public function progressionBlockers(ImagingCase $case, ?array $result = null): array
    {
        return array_values(array_unique(array_filter([
            $this->urgentBlocker($case),
            ...$this->orderBlockers($case),
            $this->consentBlocker($case),
            ...$this->exceptionBlockers($case, $result),
            $this->protocolBlocker($case),
            $this->authorizationBlocker($case),
        ])));
    }
}
