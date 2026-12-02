<?php

namespace App\Domain\Workflow;

use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\SandboxSetting;
use App\Models\User;

/**
 * Institution settings for the single RadCentria workflow: patient-centered, radiologist-led, AI-assisted.
 * The preset column is kept only for data compatibility (2026-12-02 unification): every institution follows the same
 * clinical model and the radiologist always authorizes the protocol. Settings tune logistics and review triggers; no
 * setting can move protocol authorization away from the radiologist or bypass a safety block.
 */
class WorkflowPolicy
{
    public const TOGGLES = [
        'nursing_verification_required' => 'bool',
        'protocol_assignment_actor' => ['radiologist'],
        'physician_review_trigger' => ['any_flag', 'specific_flags'],
        'review_flags' => 'list',
        'unknown_outcomes' => 'map',
    ];

    /** Rules that fire on "unknown" answers, and the outcomes an institution may choose for them. */
    public const UNKNOWN_RULES = ['allergy.prior_reaction_unknown', 'allergy.details_incomplete', 'renal.unknown_history', 'pregnancy.unknown', 'required.unknown_answer'];

    public const UNKNOWN_OUTCOME_OPTIONS = ['INFORMATION_REQUIRED', 'CLINICIAN_REVIEW_REQUIRED'];

    public function __construct(public readonly WorkflowPreset $preset, public readonly array $settings) {}

    public static function defaults(WorkflowPreset $preset): array
    {
        return [
            'nursing_verification_required' => true,
            // Radiologist-led: fixed, not an institutional option (see protocolActor()).
            'protocol_assignment_actor' => 'radiologist',
            'physician_review_trigger' => 'any_flag',
            // Used only when physician_review_trigger = specific_flags.
            'review_flags' => ['allergy.prior_reaction', 'renal.dialysis', 'renal.aki', 'renal.egfr_below_threshold', 'medication.metformin_renal', 'pregnancy.possible'],
            // Unknown answers block screening clearance by default (conservative). Unreviewed policy: docs/REVIEW.md.
            'unknown_outcomes' => array_fill_keys(self::UNKNOWN_RULES, 'INFORMATION_REQUIRED'),
            // DEMO PLACEHOLDER — site must define its own lab recency policy (docs/REVIEW.md).
            'lab_max_age_days' => 30,
            'passport_ttl_hours' => 72,
            // R04: when on, acquisition needs a documented, current consent decision (reading material is not consent).
            'consent_required' => false,
            // Who may resolve an urgent alert after assessment (institution policy). Default: a physician; nursing
            // has a working path: document the assessment and request review.
            'urgent_resolution' => 'radiologist',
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

    /**
     * The policy pinned to this case (Sprint 5): a toggle change never silently rewrites an active case's policy;
     * PolicyVersioning applies it explicitly (new version, audit, revalidation). Legacy cases without a snapshot
     * fall back to the live institution policy until a change is applied to them.
     */
    public static function for(ImagingCase $case): self
    {
        $snap = $case->policy_snapshot;
        if (is_array($snap) && isset($snap['settings'], $snap['preset'])) {
            // Cases pinned before the urgent-resolution policy existed keep the behavior they were created with.
            $snap['settings'] += ['urgent_resolution' => 'nurse_or_radiologist'];

            return new self(WorkflowPreset::from($snap['preset']), array_merge(self::defaults(WorkflowPreset::from($snap['preset'])), $snap['settings']));
        }

        return self::forInstitution($case->institution, $case->sandbox_key);
    }

    /** Serializable snapshot pinned on a case. */
    public function snapshot(): array
    {
        return ['preset' => $this->preset->value, 'settings' => $this->settings, 'fingerprint' => $this->fingerprint()];
    }

    public function fingerprint(): string
    {
        $norm = function ($v) use (&$norm) {
            if (! is_array($v)) {
                return $v;
            }
            if (array_is_list($v)) {
                $v = array_map($norm, $v);
                sort($v);

                return $v;
            }
            ksort($v);

            return array_map($norm, $v);
        };

        return hash('sha256', json_encode(['preset' => $this->preset->value, 'settings' => $norm($this->settings)]));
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

    /**
     * The radiologist authorizes the protocol — always. Stored settings or case snapshots from before the unification
     * that name the technologist are ignored, so no configuration can bypass radiologist authorization.
     */
    public function protocolActor(): Role
    {
        return Role::Radiologist;
    }

    /** @return array<string, string> rule id => ScreeningStatus value (only allowed outcomes). */
    public function unknownOutcomes(): array
    {
        $map = array_merge(array_fill_keys(self::UNKNOWN_RULES, 'INFORMATION_REQUIRED'), (array) ($this->settings['unknown_outcomes'] ?? []));

        return array_filter($map, fn ($v, $k) => in_array($k, self::UNKNOWN_RULES, true) && in_array($v, self::UNKNOWN_OUTCOME_OPTIONS, true), ARRAY_FILTER_USE_BOTH);
    }

    /** Roles allowed to resolve an urgent alert under this policy. */
    public function urgentResolverRoles(): array
    {
        return ($this->settings['urgent_resolution'] ?? 'nurse_or_radiologist') === 'radiologist' ? ['radiologist'] : ['nurse', 'radiologist'];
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
        return (bool) array_filter($findings, fn ($f) => $this->findingNeedsResolution($f));
    }

    /**
     * Does this ONE finding need an explicit, authorized resolution before acquisition? Evaluated per finding, so a
     * favorable aggregate status can never hide a blocking finding. Essential safety invariants cannot be waived by
     * toggles: urgent, out of scope, information required, unknown answers, conflicts and every rule marked
     * mandatoryReview always need resolution. Only non-mandatory review rules follow the "specific flags" toggle.
     */
    public function findingNeedsResolution(array $f): bool
    {
        $outcome = $f['outcome'] ?? null;
        if (in_array($outcome, ['URGENT_HANDOFF', 'OUT_OF_SCOPE', 'INFORMATION_REQUIRED'], true)) {
            return true;
        }
        if ($outcome !== 'CLINICIAN_REVIEW_REQUIRED') {
            return false;
        }
        if (($f['mandatoryReview'] ?? false) || ($f['fromUnknown'] ?? false) || $this->settings['physician_review_trigger'] === 'any_flag') {
            return true;
        }

        return in_array($f['ruleId'] ?? '', $this->settings['review_flags'] ?? [], true);
    }

    public function toArray(): array
    {
        return ['preset' => $this->preset->value, 'presetLabel' => $this->preset->label()] + $this->settings;
    }
}
