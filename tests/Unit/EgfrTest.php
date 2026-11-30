<?php

use App\Domain\Screening\Egfr;

/*
 * Reference values computed by hand from the published CKD-EPI 2021 equation (NIDDK):
 * eGFR = 142 × min(Scr/κ,1)^α × max(Scr/κ,1)^-1.200 × 0.9938^Age × 1.012[F]
 */
it('matches hand-computed CKD-EPI 2021 reference values', function (float $scr, int $age, string $sex, float $expected) {
    expect(Egfr::ckdEpi2021($scr, $age, $sex))->toEqualWithDelta($expected, 0.15);
})->with([
    // male, Scr 1.0, 50y: 142 × (1.0/0.9)^-1.2 × 0.9938^50
    'male 50y 1.0' => [1.0, 50, 'M', 142 * ((1.0 / 0.9) ** -1.2) * (0.9938 ** 50)],
    // female, Scr 0.7 (= κ), 40y: 142 × 1 × 1 × 0.9938^40 × 1.012
    'female 40y 0.7' => [0.7, 40, 'F', 142 * (0.9938 ** 40) * 1.012],
    // female, Scr 0.5 (< κ), 30y: 142 × (0.5/0.7)^-0.241 × 0.9938^30 × 1.012
    'female 30y 0.5' => [0.5, 30, 'F', 142 * ((0.5 / 0.7) ** -0.241) * (0.9938 ** 30) * 1.012],
    // male, Scr 3.0, 70y -> severe reduction
    'male 70y 3.0' => [3.0, 70, 'M', 142 * ((3.0 / 0.9) ** -1.2) * (0.9938 ** 70)],
]);

it('gives approximately the published magnitudes', function () {
    // Sanity anchors (rounded): male 50y Scr 1.0 ≈ 92; female 40y Scr 0.7 ≈ 112.
    expect(round(Egfr::ckdEpi2021(1.0, 50, 'M')))->toBe(92.0);
    expect(round(Egfr::ckdEpi2021(0.7, 40, 'F')))->toBe(112.0);
});

it('rejects pediatric patients, non-positive creatinine and unknown sex', function () {
    expect(fn () => Egfr::ckdEpi2021(1.0, 17, 'M'))->toThrow(InvalidArgumentException::class);
    expect(fn () => Egfr::ckdEpi2021(0, 50, 'M'))->toThrow(InvalidArgumentException::class);
    expect(fn () => Egfr::ckdEpi2021(1.0, 50, 'X'))->toThrow(InvalidArgumentException::class);
});

it('converts µmol/L to mg/dL', function () {
    expect(Egfr::toMgDl(88.4, 'µmol/L'))->toBe(1.0);
    expect(Egfr::toMgDl(1.2, 'mg/dL'))->toBe(1.2);
});
