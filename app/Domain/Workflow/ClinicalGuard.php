<?php

namespace App\Domain\Workflow;

use App\Domain\Protocols\ExamCatalog;
use App\Domain\Safety\UrgencyService;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Screening\ScreeningStatus;
use App\Models\ClinicianDecision;
use App\Models\ImagingCase;
use App\Models\Protocol;

/**
 * Centralized, server-side clinical guard. Every permissive transition (protocol selection, decision
 * acknowledgment, safety check, acquisition, closing) asks this class first. It blocks progression when:
 *  - an urgent alert is active (resolved only by authorized staff, never by a routine action);
 *  - a clinical exception (review flags, missing information, out of scope) lacks an explicit, non-stale
 *    radiologist decision (approve / modify protocol) — a routine protocol assignment never resolves one;
 *  - the case's protocol is incompatible with the order (modality, anatomical region, contrast).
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

    /** The decision that explicitly resolves a clinical exception, if any (latest, non-stale, approve/modify). */
    public function resolvingDecision(ImagingCase $case): ?ClinicianDecision
    {
        $d = $case->decisions()->latest('id')->first();

        return $d && ! $d->is_stale && $d->decision->resolvesException() ? $d : null;
    }

    /** Reason when the screening shows an exception without an explicit authorized resolution. */
    public function exceptionBlocker(ImagingCase $case, ?array $result = null): ?string
    {
        $result ??= $this->screening->evaluate($case);
        $status = $result['status'];
        $policy = WorkflowPolicy::for($case);
        $resolved = $this->resolvingDecision($case) !== null;

        return match (true) {
            $status === ScreeningStatus::UrgentHandoff => __('Screening status is URGENT_HANDOFF: hand off to staff; the routine path cannot continue.'),
            $status === ScreeningStatus::OutOfScope && ! $resolved => __('This order is outside the screening rule set: a radiologist must record an explicit decision.'),
            $status === ScreeningStatus::InformationRequired && ! $resolved => __('Information is still required (missing or unknown data is never assumed negative). Supplement it, or escalate for an explicit radiologist decision.'),
            $policy->requiresPhysicianReview($result['findings']) && ! $resolved => __('Screening flags require an explicit radiologist decision (approve or modify protocol). A routine protocol assignment does not resolve a clinical exception.'),
            default => null,
        };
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

    /** @return list<string> every reason progression toward acquisition is blocked (empty = clear). */
    public function progressionBlockers(ImagingCase $case, ?array $result = null): array
    {
        return array_values(array_filter([
            $this->urgentBlocker($case),
            $this->exceptionBlocker($case, $result),
            $this->protocolBlocker($case),
        ]));
    }
}
