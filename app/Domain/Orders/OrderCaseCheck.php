<?php

namespace App\Domain\Orders;

use App\Domain\Protocols\ExamCatalog;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Protocol;

/**
 * The single place that decides whether an imaging order can support a case and its current plan. It is evaluated on
 * the CURRENT, persisted state every time — when the order is linked and again at every transition that depends on it
 * (safety check, decision acknowledgement, acquisition) — never from what a screen showed earlier.
 *
 * Checked: institution and sandbox, patient identity (FHIR subject vs. the case patient when the order names one),
 * order status (cancelled / suspended / not an operational order), FHIR intent, modality, anatomical region,
 * laterality (conflicting = unclear), contrast (explicit request vs. plan; conflicting = unclear) and the protocol of
 * the plan. A contrast divergence between the order and the plan is acceptable only when a radiologist explicitly
 * changed the protocol (non-stale "modify protocol" decision made after the order's latest material change).
 */
final class OrderCaseCheck
{
    /** FHIR ServiceRequest intents that are operational orders; proposal / plan / directive / option never are. */
    public const OPERATIONAL_INTENTS = ['order', 'original-order', 'reflex-order', 'filler-order', 'instance-order'];

    /** Order statuses that can never support a case. */
    public const INACTIVE = ['cancelled', 'suspended', 'not_actionable'];

    /** The only statuses in which an order can support readiness (needs_info, review_required, received… never do). */
    public const OPERATIONAL_STATUSES = ['protocol_suggested', 'protocol_confirmed', 'scheduled'];

    /** Regions where the side matters: an order for them must state it. */
    public const LATERAL_REGIONS = ['Ankle', 'Wrist', 'Knee', 'Shoulder', 'Hip', 'Elbow', 'Hand', 'Foot'];

    /** Value of a field only when stated (documented) or professionally verified; unknown / conflicting / inferred → null. */
    public static function value(ImagingOrder $o, string $k): ?string
    {
        $f = $o->fields[$k] ?? [];

        return in_array($f['state'] ?? null, ['documented', 'verified'], true) ? ($f['value'] ?? null) : null;
    }

    public static function state(ImagingOrder $o, string $k): string
    {
        return (string) ($o->fields[$k]['state'] ?? 'unknown');
    }

    /** Is the order's stated contrast compatible with a plan contrast (none | iv_iodinated | iv_gadolinium)? */
    public static function contrastMatches(?string $orderContrast, ?string $planContrast): bool
    {
        return match ($orderContrast) {
            null => false, // not stated: never assumed compatible (nor read as a request)
            'none' => $planContrast === 'none',
            'gadolinium' => $planContrast === 'iv_gadolinium',
            'iodinated' => $planContrast === 'iv_iodinated',
            default => $planContrast !== null && $planContrast !== 'none', // "contrast requested", type not stated
        };
    }

    /**
     * Every reason this order cannot support this case and plan (empty = compatible).
     *
     * @return list<string>
     */
    public static function problems(ImagingOrder $o, ImagingCase $case, ?Protocol $protocol = null, bool $contrastChangeAccepted = false, bool $contradictionsOnly = false): array
    {
        $out = [];
        // Linking refuses contradictions only; missing information (status not operational, indication or contrast not
        // confirmed, FHIR intent not verifiable) may be linked but always blocks readiness.
        $missing = fn (string $m) => $contradictionsOnly ? null : $m;
        if ($o->institution_id !== $case->institution_id || $o->sandbox_key !== $case->sandbox_key) {
            return [__('The order belongs to another institution or workspace.')];
        }
        if (in_array($o->status, self::INACTIVE, true)) {
            $out[] = __('The order :ref is :status: it cannot support this exam.', ['ref' => $o->reference, 'status' => __($o->status)]);
        } elseif (! in_array($o->status, self::OPERATIONAL_STATUSES, true)) {
            $out[] = $missing(__('The order :ref is :status: it must be clarified or reviewed before it can support this exam.', ['ref' => $o->reference, 'status' => __(str_replace('_', ' ', $o->status))]));
        }
        $intent = $o->fhir_intent ?? (is_string($o->raw_resource['intent'] ?? null) ? $o->raw_resource['intent'] : null);
        if ($o->raw_resource && ! in_array($intent, self::OPERATIONAL_INTENTS, true)) {
            $out[] = $intent === null
                ? $missing(__('The FHIR request has no verifiable intent: clarify that it is an operational order.'))
                : __('The FHIR request has intent ":intent": it is not an operational order.', ['intent' => $intent]);
        }
        if (! in_array(self::state($o, 'indication'), ['documented', 'verified'], true)) {
            $out[] = $missing(__('The clinical indication is not confirmed in the order.'));
        }
        if ($subject = self::subjectId($o)) {
            $patient = $case->patient;
            if (! $patient || (string) $patient->external_id !== $subject) {
                $out[] = __('Patient identity does not match: the order is for Patient/:subject, not for this case\'s patient.', ['subject' => $subject]);
            }
        }
        $modality = self::value($o, 'modality');
        if ($modality !== $case->modality) {
            $out[] = __('Modality: the order states :o, the case is :c.', ['o' => $modality ?? __('not confirmed'), 'c' => $case->modality]);
        }
        $region = self::value($o, 'body_region');
        $caseRegion = ExamCatalog::regionFor($case);
        if ($region === null || $caseRegion === null || strcasecmp($region, $caseRegion) !== 0) {
            $out[] = __('Region: the order states :o, the case is :c.', ['o' => $region ?? __('not confirmed'), 'c' => $caseRegion ?? '?']);
        }
        if (self::state($o, 'laterality') === 'conflicting') {
            $out[] = __('Laterality is conflicting in the order: clarify with the requesting physician.');
        } elseif ($caseRegion && in_array($caseRegion, self::LATERAL_REGIONS, true) && self::value($o, 'laterality') === null) {
            $out[] = $missing(__('Laterality is not stated in the order for a lateral exam: clarify with the requesting physician.'));
        }
        if (self::state($o, 'contrast_requested') === 'conflicting') {
            $out[] = __('Contrast is conflicting in the order: clarify with the requesting physician.');
        } else {
            $orderContrast = self::value($o, 'contrast_requested');
            $plan = $protocol?->contrast ?? $case->contrast;
            if ($orderContrast === null) {
                $out[] = $missing(__('The order does not state whether contrast is requested: verify the contrast field with the requester.'));
            } elseif (! self::contrastMatches($orderContrast, $plan) && ! $contrastChangeAccepted) {
                $out[] = __('Contrast: the order states :o, the plan uses :p. Amend the order or have a radiologist document a protocol modification.', [
                    'o' => self::orderContrastLabel($orderContrast), 'p' => self::contrastLabel($plan),
                ]);
            }
        }

        return array_values(array_filter($out));
    }

    public static function orderContrastLabel(?string $c): string
    {
        return match ($c) {
            'none' => __('no contrast'),
            'gadolinium' => __('gadolinium contrast'),
            'iodinated' => __('iodinated contrast'),
            null => __('unknown'),
            default => __('contrast requested'),
        };
    }

    public static function contrastLabel(?string $c): string
    {
        return match ($c) {
            'none' => __('no contrast'),
            'iv_gadolinium' => __('IV gadolinium contrast'),
            'iv_iodinated' => __('IV iodinated contrast'),
            default => __('unknown'),
        };
    }

    /** Patient id named by a FHIR order (Patient/<id>), or null for orders that name no patient. */
    public static function subjectId(ImagingOrder $o): ?string
    {
        $ref = (string) ($o->raw_resource['subject']['reference'] ?? '');

        return preg_match('#^Patient/([A-Za-z0-9\-.]{1,64})$#', $ref, $m) ? $m[1] : null;
    }
}
