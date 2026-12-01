<?php

namespace App\Domain\Screening;

use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Workflow\WorkflowPolicy;
use App\Models\ImagingCase;
use App\Models\ScreeningResult;
use Carbon\CarbonImmutable;

/**
 * Deterministic screening: rules are evaluated in PHP, separate from the LLM.
 */
class ScreeningEngine
{
    public static function ruleSet(): array
    {
        static $set = null;

        return $set ??= require __DIR__.'/RuleSets/ct_iodinated_v1.php';
    }

    /** Public, serializable view of the rule set (no closures). */
    public static function describe(): array
    {
        $set = self::ruleSet();

        return [
            'id' => $set['id'],
            'version' => $set['version'],
            'title' => $set['title'],
            'status' => $set['status'],
            'approvedBy' => $set['approvedBy'],
            'approvedAt' => $set['approvedAt'],
            'thresholds' => $set['thresholds'],
            'rules' => array_map(fn ($r) => [
                'id' => $r['id'],
                'version' => $r['version'],
                'inputs' => $r['inputs'],
                'outcome' => $r['outcome']->value,
                'message' => $r['message'],
                'sources' => $r['sources'],
                'status' => $r['status'],
            ], $set['rules']),
        ];
    }

    /**
     * Evaluate the case's current facts. Does not persist.
     *
     * @return array{status: ScreeningStatus, findings: list<array>, egfr: array, ruleset: array}
     */
    public function evaluate(ImagingCase $case): array
    {
        $case->loadMissing('patient', 'institution');
        $set = self::ruleSet();
        $facts = app(FactService::class)->current($case);
        $v = fn (string $key) => $facts[$key]->value ?? null;

        $patient = $case->patient;
        // Partial birth dates (FHIR YYYY / YYYY-MM) give an age range: each rule uses the conservative bound.
        [$ageMin, $ageMax] = $patient->ageBounds();
        $age = $ageMin;
        $sex = self::clinicalSex($patient->sex, $v('clinical_sex'));
        $policy = WorkflowPolicy::for($case);

        $missing = array_values(array_filter(
            FactCatalog::requiredKeys($patient),
            fn ($k) => $v($k) === null,
        ));

        $egfr = $this->egfrContext($facts, $ageMin, $ageMax, $sex, $policy->labMaxAgeDays(), $v, (float) $set['thresholds']['egfr_review_below']);

        $risks = [];
        if ($ageMax > $set['thresholds']['renal_screening_age_over']) {
            $risks[] = 'age > '.$set['thresholds']['renal_screening_age_over'];
        }
        foreach (['kidney_disease' => 'kidney disease history', 'diabetes' => 'diabetes', 'metformin' => 'metformin', 'hypertension_treated' => 'treated hypertension'] as $k => $label) {
            if ($v($k) === 'yes') {
                $risks[] = $label;
            }
        }

        $ctx = [
            'exam' => ['modality' => $case->modality, 'contrast' => $case->contrast],
            'patient' => ['age' => $ageMin, 'ageMax' => $ageMax, 'sex' => $sex],
            'v' => $v,
            'missing' => $missing,
            'egfr' => $egfr,
            'renalRiskFactors' => $risks,
            't' => $set['thresholds'],
        ];

        $findings = [];
        $status = ScreeningStatus::Complete;

        $unknownOutcomes = $policy->unknownOutcomes();
        foreach ($set['rules'] as $rule) {
            if (! ($rule['condition'])($ctx)) {
                continue;
            }
            // Unknown answers: the institution chooses "information required" or "clinician review" — never clearance.
            $fromUnknown = (bool) ($rule['unknownRule'] ?? false);
            $outcome = $fromUnknown && isset($unknownOutcomes[$rule['id']])
                ? ScreeningStatus::from($unknownOutcomes[$rule['id']])
                : $rule['outcome'];
            $findings[] = [
                'ruleId' => $rule['id'],
                'ruleVersion' => $rule['version'],
                'ruleStatus' => $rule['status'],
                'outcome' => $outcome->value,
                'fromUnknown' => $fromUnknown,
                // Translated display text (DRAFT translations of DRAFT rules); the rule id/version stay the reference.
                'message' => __($rule['message'], [
                    'missing' => implode(', ', array_map(fn ($k) => __(FactCatalog::get($k)['label']), $missing)),
                    'risks' => implode(', ', array_map(fn ($r) => __($r), $risks)),
                    'egfrStatus' => __($egfr['status']),
                    'egfr' => (string) ($egfr['value'] ?? ''),
                ]),
                'sources' => $rule['sources'],
            ];
            if ($outcome->severity() > $status->severity()) {
                $status = $outcome;
            }
            // Out-of-scope stops evaluation: other rules do not apply.
            if ($rule['outcome'] === ScreeningStatus::OutOfScope) {
                break;
            }
        }

        return [
            'status' => $status,
            'findings' => $findings,
            'egfr' => $egfr,
            'ruleset' => ['id' => $set['id'], 'version' => $set['version'], 'status' => $set['status']],
        ];
    }

    /** Evaluate and store a result for the current case version (idempotent per version). */
    public function evaluateAndStore(ImagingCase $case): ScreeningResult
    {
        $existing = $case->screeningResults()->where('case_version', $case->version)->latest('id')->first();
        if ($existing) {
            return $existing;
        }
        $r = $this->evaluate($case);

        return $case->screeningResults()->create([
            'case_version' => $case->version,
            'ruleset_id' => $r['ruleset']['id'],
            'ruleset_version' => $r['ruleset']['version'],
            'ruleset_status' => $r['ruleset']['status'],
            'status' => $r['status']->value,
            'findings' => $r['findings'],
            'egfr' => $r['egfr'],
        ]);
    }

    /** Sex used by sex-specific equations: the patient's recorded clinical sex, else a staff-confirmed clinical_sex fact. */
    public static function clinicalSex(?string $recorded, ?string $fact): string
    {
        if (in_array($recorded, ['F', 'M'], true)) {
            return $recorded;
        }

        return match ($fact) {
            'female' => 'F',
            'male' => 'M',
            default => 'U',
        };
    }

    private function egfrContext(array $facts, int $ageMin, int $ageMax, string $sex, int $maxAgeDays, callable $v, float $threshold): array
    {
        $base = ['equation' => 'CKD-EPI 2021 (race-free)', 'value' => null, 'exact' => null, 'creatinine' => null, 'enteredAs' => null, 'observedOn' => null, 'maxAgeDays' => $maxAgeDays];

        if ($ageMin < 18) {
            return $base + ['status' => 'not_applicable', 'reason' => $ageMin === $ageMax ? __('pediatric patient') : __('age range includes under 18 (partial birth date)')];
        }
        if ($ageMin !== $ageMax) {
            return $base + ['status' => 'not_applicable', 'reason' => __('exact age unknown (partial birth date: :min–:max y) — eGFR not computed', ['min' => $ageMin, 'max' => $ageMax])];
        }
        if (! in_array($sex, ['F', 'M'], true)) {
            return $base + ['status' => 'not_applicable', 'reason' => __('clinical sex not recorded — CKD-EPI 2021 cannot be computed')];
        }
        $scr = $facts['serum_creatinine'] ?? null;
        if (! $scr) {
            return $base + ['status' => 'missing', 'reason' => __('no serum creatinine on file')];
        }
        $observed = $scr->observed_on ? CarbonImmutable::parse($scr->observed_on) : null;
        $base['creatinine'] = round((float) $scr->value, 2);
        $base['enteredAs'] = $scr->entered_unit ? trim($scr->entered_value.' '.$scr->entered_unit) : null;
        $base['observedOn'] = $observed?->toDateString();

        if (! $observed) {
            return $base + ['status' => 'stale', 'reason' => __('lab date unknown')];
        }
        if ($observed->isFuture()) {
            return $base + ['status' => 'stale', 'reason' => __('lab date in the future')];
        }
        if ($observed->diffInDays(now()) > $maxAgeDays) {
            return $base + ['status' => 'stale', 'reason' => __('older than :days days', ['days' => $maxAgeDays])];
        }
        // Full precision for every comparison; the displayed value never contradicts it.
        $exact = Egfr::exact((float) $scr->value, $ageMin, $sex);
        $base['exact'] = $exact;
        $base['value'] = Egfr::displayValue($exact, $threshold);

        if ($v('recent_aki') === 'yes' || $v('dialysis') === 'yes') {
            return array_merge($base, ['status' => 'unreliable', 'reason' => __('AKI or dialysis — eGFR not interpretable')]);
        }

        return $base + ['status' => 'ok', 'reason' => null];
    }
}
