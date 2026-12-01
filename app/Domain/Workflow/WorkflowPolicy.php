<?php

namespace App\Domain\Workflow;

use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\SandboxSetting;
use App\Models\User;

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
        'unknown_outcomes' => 'map',
    ];

    /** Rules that fire on "unknown" answers, and the outcomes an institution may choose for them. */
    public const UNKNOWN_RULES = ['allergy.prior_reaction_unknown', 'allergy.details_incomplete', 'renal.unknown_history', 'pregnancy.unknown'];

    public const UNKNOWN_OUTCOME_OPTIONS = ['INFORMATION_REQUIRED', 'CLINICIAN_REVIEW_REQUIRED'];

    public function __construct(public readonly WorkflowPreset $preset, public readonly array $settings) {}

    public static function defaults(WorkflowPreset $preset): array
    {
        return [
            'nursing_verification_required' => true,
            'protocol_assignment_actor' => $preset === WorkflowPreset::StandingProtocol ? 'technologist' : 'radiologist',
            'physician_review_trigger' => 'any_flag',
            // Used only when physician_review_trigger = specific_flags.
            'review_flags' => ['allergy.prior_reaction', 'renal.dialysis', 'renal.aki', 'renal.egfr_below_threshold', 'medication.metformin_renal', 'pregnancy.possible'],
            // Unknown answers block screening clearance by default (conservative). Unreviewed policy: docs/REVIEW.md.
            'unknown_outcomes' => array_fill_keys(self::UNKNOWN_RULES, 'INFORMATION_REQUIRED'),
            // DEMO PLACEHOLDER — site must define its own lab recency policy (docs/REVIEW.md).
            'lab_max_age_days' => 30,
            'passport_ttl_hours' => 72,
        ];
    }

    /**
     * Effective policy: preset defaults → institution settings → (sandbox only) the visitor's private overrides.
     * A sandbox's toggles never change the institution row, so other visitors and the shared seed are unaffected.
     */
    public static function forInstitution(Institution $institution, ?string $sandboxKey = null): self
    {
        $settings = array_merge(self::defaults($institution->preset), $institution->settings ?? []);
        if ($sandboxKey !== null) {
            $settings = array_merge($settings, self::sandboxOverrides($institution, $sandboxKey));
        }

        return new self($institution->preset, $settings);
    }

    public static function for(ImagingCase $case): self
    {
        return self::forInstitution($case->institution, $case->sandbox_key);
    }

    public static function forUser(User $user): self
    {
        return self::forInstitution($user->institution, $user->sandbox_key);
    }

    public static function sandboxOverrides(Institution $institution, string $sandboxKey): array
    {
        return SandboxSetting::where('sandbox_key', $sandboxKey)->where('institution_id', $institution->id)->value('settings') ?? [];
    }

    public function nursingRequired(): bool
    {
        return (bool) $this->settings['nursing_verification_required'];
    }

    public function protocolActor(): Role
    {
        return Role::from($this->settings['protocol_assignment_actor']);
    }

    /** @return array<string, string> rule id => ScreeningStatus value (only allowed outcomes). */
    public function unknownOutcomes(): array
    {
        $map = array_merge(array_fill_keys(self::UNKNOWN_RULES, 'INFORMATION_REQUIRED'), (array) ($this->settings['unknown_outcomes'] ?? []));

        return array_filter($map, fn ($v, $k) => in_array($k, self::UNKNOWN_RULES, true) && in_array($v, self::UNKNOWN_OUTCOME_OPTIONS, true), ARRAY_FILTER_USE_BOTH);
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
        // Unknown answers routed to review always need the physician, whatever the specific-flag list says.
        if ($this->settings['physician_review_trigger'] === 'any_flag' || array_filter($reviewFindings, fn ($f) => $f['fromUnknown'] ?? false)) {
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
