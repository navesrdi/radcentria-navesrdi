<?php

namespace App\Domain\Workflow;

use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\ImagingCase;
use App\Models\Institution;

/**
 * Preset + admin toggles for one institution. Presets are examples, not legal rules.
 */
class WorkflowPolicy
{
    public const TOGGLES = [
        'nursing_verification_required' => 'bool',
        'protocol_assignment_actor' => ['technologist', 'radiologist'],
        'physician_review_trigger' => ['any_flag', 'specific_flags'],
        'review_flags' => 'list',
    ];

    public function __construct(public readonly WorkflowPreset $preset, public readonly array $settings) {}

    public static function defaults(WorkflowPreset $preset): array
    {
        return [
            'nursing_verification_required' => true,
            'protocol_assignment_actor' => $preset === WorkflowPreset::StandingProtocol ? 'technologist' : 'radiologist',
            'physician_review_trigger' => 'any_flag',
            // Used only when physician_review_trigger = specific_flags.
            'review_flags' => ['allergy.prior_reaction', 'renal.dialysis', 'renal.aki', 'renal.egfr_below_threshold', 'medication.metformin_renal', 'pregnancy.possible'],
            // DEMO PLACEHOLDER — site must define its own lab recency policy (docs/REVIEW.md).
            'lab_max_age_days' => 30,
            'passport_ttl_hours' => 72,
        ];
    }

    public static function forInstitution(Institution $institution): self
    {
        return new self($institution->preset, array_merge(self::defaults($institution->preset), $institution->settings ?? []));
    }

    public static function for(ImagingCase $case): self
    {
        return self::forInstitution($case->institution);
    }

    public function nursingRequired(): bool
    {
        return (bool) $this->settings['nursing_verification_required'];
    }

    public function protocolActor(): Role
    {
        return Role::from($this->settings['protocol_assignment_actor']);
    }

    public function labMaxAgeDays(): int
    {
        return (int) $this->settings['lab_max_age_days'];
    }

    public function passportTtlHours(): int
    {
        return (int) $this->settings['passport_ttl_hours'];
    }

    /**
     * Does this screening finding set require a physician before acquisition?
     * INFORMATION_REQUIRED, URGENT and OUT_OF_SCOPE always block (missing data is never assumed negative).
     */
    public function requiresPhysicianReview(array $findings): bool
    {
        $reviewFindings = array_filter($findings, fn ($f) => $f['outcome'] === 'CLINICIAN_REVIEW_REQUIRED');
        if ($reviewFindings === []) {
            return false;
        }
        if ($this->settings['physician_review_trigger'] === 'any_flag') {
            return true;
        }
        $flags = $this->settings['review_flags'] ?? [];

        return (bool) array_filter($reviewFindings, fn ($f) => in_array($f['ruleId'], $flags, true));
    }

    public function toArray(): array
    {
        return ['preset' => $this->preset->value, 'presetLabel' => $this->preset->label()] + $this->settings;
    }
}
