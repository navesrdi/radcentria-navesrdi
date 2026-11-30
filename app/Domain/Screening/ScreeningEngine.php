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
        $age = $patient->ageOn();
        $policy = WorkflowPolicy::for($case);

        $missing = array_values(array_filter(
            FactCatalog::requiredKeys($patient),
            fn ($k) => $v($k) === null,
        ));

        $egfr = $this->egfrContext($facts, $age, $patient->sex, $policy->labMaxAgeDays(), $v);

        $risks = [];
        if ($age > $set['thresholds']['renal_screening_age_over']) {
            $risks[] = 'age > '.$set['thresholds']['renal_screening_age_over'];
        }
        foreach (['kidney_disease' => 'kidney disease history', 'diabetes' => 'diabetes', 'metformin' => 'metformin', 'hypertension_treated' => 'treated hypertension'] as $k => $label) {
            if ($v($k) === 'yes') {
                $risks[] = $label;
            }
        }

        $ctx = [
            'exam' => ['modality' => $case->modality, 'contrast' => $case->contrast],
            'patient' => ['age' => $age, 'sex' => $patient->sex],
            'v' => $v,
            'missing' => $missing,
            'egfr' => $egfr,
            'renalRiskFactors' => $risks,
            't' => $set['thresholds'],
        ];

        $findings = [];
        $status = ScreeningStatus::Complete;

        foreach ($set['rules'] as $rule) {
            if (! ($rule['condition'])($ctx)) {
                continue;
            }
            $findings[] = [
                'ruleId' => $rule['id'],
                'ruleVersion' => $rule['version'],
                'ruleStatus' => $rule['status'],
                'outcome' => $rule['outcome']->value,
                'message' => strtr($rule['message'], [
                    ':missing' => implode(', ', array_map(fn ($k) => FactCatalog::get($k)['label'], $missing)),
                    ':risks' => implode(', ', $risks),
                    ':egfrStatus' => $egfr['status'],
                    ':egfr' => (string) ($egfr['value'] ?? ''),
                ]),
                'sources' => $rule['sources'],
            ];
            if ($rule['outcome']->severity() > $status->severity()) {
                $status = $rule['outcome'];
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

    private function egfrContext(array $facts, int $age, string $sex, int $maxAgeDays, callable $v): array
    {
        $base = ['equation' => 'CKD-EPI 2021 (race-free)', 'value' => null, 'creatinine' => null, 'observedOn' => null, 'maxAgeDays' => $maxAgeDays];

        if ($age < 18) {
            return $base + ['status' => 'not_applicable', 'reason' => 'pediatric patient'];
        }
        if (! in_array($sex, ['F', 'M'], true)) {
            return $base + ['status' => 'not_applicable', 'reason' => 'sex not recorded — CKD-EPI 2021 cannot be computed'];
        }
        $scr = $facts['serum_creatinine'] ?? null;
        if (! $scr) {
            return $base + ['status' => 'missing', 'reason' => 'no serum creatinine on file'];
        }
        $observed = $scr->observed_on ? CarbonImmutable::parse($scr->observed_on) : null;
        $base['creatinine'] = (float) $scr->value;
        $base['observedOn'] = $observed?->toDateString();

        if (! $observed) {
            return $base + ['status' => 'stale', 'reason' => 'lab date unknown'];
        }
        if ($observed->isFuture()) {
            return $base + ['status' => 'stale', 'reason' => 'lab date in the future'];
        }
        if ($observed->diffInDays(now()) > $maxAgeDays) {
            return $base + ['status' => 'stale', 'reason' => "older than {$maxAgeDays} days"];
        }
        if ($v('recent_aki') === 'yes' || $v('dialysis') === 'yes') {
            $base['value'] = Egfr::ckdEpi2021((float) $scr->value, $age, $sex);

            return array_merge($base, ['status' => 'unreliable', 'reason' => 'AKI or dialysis — eGFR not interpretable']);
        }

        $base['value'] = Egfr::ckdEpi2021((float) $scr->value, $age, $sex);

        return $base + ['status' => 'ok', 'reason' => null];
    }
}
