<?php

namespace App\Domain\Screening;

use InvalidArgumentException;

/**
 * Race-free CKD-EPI 2021 creatinine equation for adults (NIDDK).
 *
 * eGFR = 142 × min(Scr/κ, 1)^α × max(Scr/κ, 1)^-1.200 × 0.9938^Age × 1.012 [if female]
 * κ = 0.7 (female) / 0.9 (male); α = -0.241 (female) / -0.302 (male); Scr in mg/dL.
 *
 * eGFR is never an authorization by itself.
 */
final class Egfr
{
    public const MICROMOL_PER_MG_DL = 88.4;

    /** Rounded to 1 decimal for display. Threshold comparisons must use exact(). */
    public static function ckdEpi2021(float $creatinineMgDl, int $ageYears, string $sex): float
    {
        return round(self::exact($creatinineMgDl, $ageYears, $sex), 1);
    }

    /** Full internal precision (no rounding) — used for every threshold comparison. */
    public static function exact(float $creatinineMgDl, int $ageYears, string $sex): float
    {
        if ($ageYears < 18) {
            throw new InvalidArgumentException('CKD-EPI 2021 is for adults (18+).');
        }
        if ($creatinineMgDl <= 0) {
            throw new InvalidArgumentException('Creatinine must be positive.');
        }
        $female = match (strtoupper($sex)) {
            'F' => true,
            'M' => false,
            default => throw new InvalidArgumentException('Sex must be F or M for CKD-EPI 2021.'),
        };

        $kappa = $female ? 0.7 : 0.9;
        $alpha = $female ? -0.241 : -0.302;
        $ratio = $creatinineMgDl / $kappa;

        return 142
            * (min($ratio, 1.0) ** $alpha)
            * (max($ratio, 1.0) ** -1.200)
            * (0.9938 ** $ageYears)
            * ($female ? 1.012 : 1.0);
    }

    /** Display value that never contradicts the threshold comparison (e.g. 29.96 shows as 29.9, not 30.0). */
    public static function displayValue(float $exact, float $threshold): float
    {
        $display = round($exact, 1);

        return ($exact < $threshold && $display >= $threshold) ? floor($exact * 10) / 10 : $display;
    }

    public static function toMgDl(float $value, string $unit): float
    {
        return match (strtolower(str_replace(['µ', 'μ'], 'u', $unit))) {
            'mg/dl' => $value,
            'umol/l' => $value / self::MICROMOL_PER_MG_DL, // full precision; the entered value is kept on the fact
            default => throw new InvalidArgumentException("Unsupported creatinine unit: {$unit}"),
        };
    }
}
