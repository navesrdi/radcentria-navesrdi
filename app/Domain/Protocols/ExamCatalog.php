<?php

namespace App\Domain\Protocols;

use App\Models\ImagingCase;
use App\Models\Protocol;

/**
 * Orderable demo exams (synthetic) and the protocol compatibility rule.
 * A protocol must match the order's modality and anatomical region. Its contrast must match the order,
 * except when a radiologist explicitly modifies the protocol (a documented clinical decision).
 */
class ExamCatalog
{
    public const EXAMS = [
        'CT-AP-IV' => ['name' => 'CT abdomen and pelvis with IV contrast', 'modality' => 'CT', 'contrast' => 'iv_iodinated', 'region' => 'Abdomen/Pelvis', 'indication' => 'Synthetic indication: follow-up of abdominal pain.'],
        'CT-HEAD-NC' => ['name' => 'CT head without contrast', 'modality' => 'CT', 'contrast' => 'none', 'region' => 'Head', 'indication' => 'Synthetic indication: headache evaluation.'],
        // Sprint 5: MR orders (MRI safety rule set). MR protocols are DRAFT placeholders: acquisition is never simulated.
        'MR-BRAIN-NC' => ['name' => 'MRI brain without contrast', 'modality' => 'MR', 'contrast' => 'none', 'region' => 'Head', 'indication' => 'Synthetic indication: chronic headache.'],
        'MR-BRAIN-GAD' => ['name' => 'MRI brain with gadolinium contrast', 'modality' => 'MR', 'contrast' => 'iv_gadolinium', 'region' => 'Head', 'indication' => 'Synthetic indication: follow-up of a known lesion.'],
    ];

    public static function get(string $code): ?array
    {
        return self::EXAMS[$code] ?? null;
    }

    public static function regionFor(ImagingCase $case): ?string
    {
        return $case->body_region ?: (self::EXAMS[$case->exam_code]['region'] ?? null);
    }

    /** Human-readable reason when the protocol is not compatible with the order; null when compatible. */
    public static function incompatibility(ImagingCase $case, Protocol $protocol, bool $allowContrastChange = false): ?string
    {
        if ($protocol->modality !== $case->modality) {
            return __('Protocol :code is :modality; the order is :order.', ['code' => $protocol->code, 'modality' => $protocol->modality, 'order' => $case->modality]);
        }
        $region = self::regionFor($case);
        if ($region === null) {
            return __('The order has no anatomical region on record; a compatible protocol cannot be confirmed.');
        }
        if (strcasecmp($protocol->body_region, $region) !== 0) {
            return __('Protocol :code covers :region; the order is for :order.', ['code' => $protocol->code, 'region' => $protocol->body_region, 'order' => $region]);
        }
        if (! $allowContrastChange && $protocol->contrast !== $case->contrast) {
            $label = fn ($c) => match ($c) {
                'none' => __('no contrast'),
                'iv_gadolinium' => __('IV gadolinium contrast'),
                default => __('IV iodinated contrast'),
            };

            return __('Protocol :code uses :contrast; the order specifies :order. Only a radiologist\'s documented protocol modification may change contrast.', ['code' => $protocol->code, 'contrast' => $label($protocol->contrast), 'order' => $label($case->contrast)]);
        }

        return null;
    }
}
