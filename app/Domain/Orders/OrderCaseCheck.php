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
            null => true, // not stated: no contradiction (it is never read as a request either)
            'none' => $planContrast === 'none',
            default => $planContrast !== null && $planContrast !== 'none',
        };
    }

    /**
     * Every reason this order cannot support this case and plan (empty = compatible).
     *
     * @return list<string>
     */
    public static function problems(ImagingOrder $o, ImagingCase $case, ?Protocol $protocol = null, bool $contrastChangeAccepted = false): array
    {
        $out = [];
        if ($o->institution_id !== $case->institution_id || $o->sandbox_key !== $case->sandbox_key) {
            return [__('The order belongs to another institution or workspace.')];
        }
        if (in_array($o->status, self::INACTIVE, true)) {
            $out[] = __('The order :ref is :status: it cannot support this exam.', ['ref' => $o->reference, 'status' => __($o->status)]);
        }
        $intent = $o->fhir_intent ?? ($o->raw_resource['intent'] ?? null);
        if ($o->raw_resource && $intent !== null && ! in_array($intent, self::OPERATIONAL_INTENTS, true)) {
            $out[] = __('The FHIR request has intent ":intent": it is not an operational order.', ['intent' => $intent]);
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
        }
        if (self::state($o, 'contrast_requested') === 'conflicting') {
            $out[] = __('Contrast is conflicting in the order: clarify with the requesting physician.');
        } else {
            $orderContrast = self::value($o, 'contrast_requested');
            $plan = $protocol?->contrast ?? $case->contrast;
            if (! self::contrastMatches($orderContrast, $plan) && ! $contrastChangeAccepted) {
                $out[] = __('Contrast: the order states :o, the plan uses :p. Amend the order or have a radiologist document a protocol modification.', [
                    'o' => $orderContrast === 'none' ? __('no contrast') : __('contrast requested'), 'p' => self::contrastLabel($plan),
                ]);
            }
        }

        return $out;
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
