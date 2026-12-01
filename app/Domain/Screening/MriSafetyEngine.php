<?php

namespace App\Domain\Screening;

use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Domain\Workflow\WorkflowPolicy;
use App\Models\ImagingCase;
use App\Models\MriImplant;

/**
 * MRI safety screening (Sprint 5) — deterministic, separate from the LLM, separate from the CT rule set.
 *
 * STATUS: DRAFT — structured by the coding agent from the ACR Manual on MR Safety (2024 edition referenced by the
 * 2026 ACR page) and the FDA guidance on MR labeling terminology. NOT clinically approved (docs/REVIEW.md §H).
 *
 * What it does: it never assigns an MR status. It checks that every reported implant/device is identified to the
 * exact make and model, that its status (MR Safe / MR Conditional / MR Unsafe) was transcribed from documentation by
 * staff, that conditional labeling and the local scanner were recorded, that nothing conflicts, and that an
 * authorized professional verified the record. Findings tagged resolution = "verification" are never resolved by a
 * radiologist decision alone; "blocked" findings (MR Unsafe) cannot be resolved in the app at all.
 * The CT rule set's OUT_OF_SCOPE status never applies to MR orders (they have this rule set instead).
 */
class MriSafetyEngine
{
    public static function ruleSet(): array
    {
        return [
            'id' => 'mri-safety',
            'version' => 'v1',
            'title' => 'MRI implant and device safety pre-screening',
            'status' => 'DRAFT',
            'approvedBy' => null,
            'approvedAt' => null,
            'thresholds' => [],
        ];
    }

    private const SOURCES = [
        'acr' => ['sourceId' => 'acr-mr-safety-manual', 'section' => 'Screening of patients with implants, devices and foreign bodies'],
        'fda' => ['sourceId' => 'fda-mr-labeling', 'section' => 'MR Safe, MR Conditional and MR Unsafe terminology and labeling'],
        'gbca' => ['sourceId' => 'acr-contrast-gbca', 'section' => 'Gadolinium-based contrast agents — allergic-like reactions'],
    ];

    /** @return array{status: ScreeningStatus, findings: list<array>, factStates: array, egfr: array, ruleset: array, implants: list<array>} */
    public function evaluate(ImagingCase $case): array
    {
        $case->loadMissing('patient', 'institution');
        $facts = app(FactService::class)->current($case);
        $v = fn (string $k) => $facts[$k]->value ?? null;
        $policy = WorkflowPolicy::for($case);
        $unknownOutcomes = $policy->unknownOutcomes();
        $implants = MriImplant::where('imaging_case_id', $case->id)->where('status', 'active')->orderBy('record_no')->get();
        $required = FactCatalog::requiredKeysFor($case);
        $missing = array_values(array_filter($required, fn ($k) => $v($k) === null));
        $unknowns = array_values(array_filter(array_keys($facts), fn ($k) => FactCatalog::isSafety($k) && $v($k) === 'unknown'
            && FactCatalog::appliesTo(FactCatalog::get($k), 'MR', $case->contrast) && $k !== 'mr_implant'));
        $conflicts = app(FactService::class)->conflicts($case);
        $label = fn (array $keys) => implode(', ', array_map(fn ($k) => __(FactCatalog::get($k)['label']), $keys));

        $f = [];
        $add = function (string $id, ScreeningStatus $outcome, string $message, array $extra = []) use (&$f) {
            $f[] = $extra + [
                'ruleId' => $id, 'key' => $id, 'ruleVersion' => '1.0.0-draft', 'ruleStatus' => 'DRAFT', 'outcome' => $outcome->value,
                'fromUnknown' => false, 'mandatoryReview' => $outcome === ScreeningStatus::ClinicianReviewRequired, 'resolution' => 'decision',
                'message' => $message, 'sources' => [self::SOURCES['acr']],
            ];
        };

        if ($v('urgent_symptoms') === 'yes') {
            $add('safety.urgent', ScreeningStatus::UrgentHandoff, __('Urgent symptoms reported — tell the staff now / seek emergency care. Not handled by the queue.'), ['sources' => []]);
        }
        if ($missing !== []) {
            $add('required.unanswered', ScreeningStatus::InformationRequired, __('Not answered (never assumed negative): :missing.', ['missing' => $label($missing)]), ['sources' => []]);
        }
        if ($conflicts !== []) {
            $add('facts.conflicting', ScreeningStatus::InformationRequired, __('Conflicting answers from different sources (staff must confirm one value): :conflicts.', ['conflicts' => $label($conflicts)]), ['sources' => []]);
        }
        if ($unknowns !== []) {
            $outcome = ScreeningStatus::from($unknownOutcomes['required.unknown_answer'] ?? 'INFORMATION_REQUIRED');
            $add('required.unknown_answer', $outcome, __('Answered "unknown" (never treated as negative): :unknowns.', ['unknowns' => $label($unknowns)]), ['fromUnknown' => true, 'sources' => []]);
        }

        // Implants: a "yes" or "unknown" needs every implant/device recorded by staff before anything else.
        if (in_array($v('mr_implant'), ['yes', 'unknown'], true) && $implants->isEmpty()) {
            $add('mri.implant_not_recorded', ScreeningStatus::InformationRequired, $v('mr_implant') === 'yes'
                ? __('The patient reports an implant, device or metal: staff must record each one (manufacturer, model, documentation) in the MRI Safety Navigator.')
                : __('The patient is not sure about implants, devices or metal: staff must clarify and record each one, or record that there is none.'), ['resolution' => 'verification']);
        }
        if (in_array($v('mr_metal_fragments'), ['yes', 'unknown'], true)) {
            $add('mri.metal_fragments', ScreeningStatus::ClinicianReviewRequired, __('Possible metallic foreign body (injury or metalwork): needs MR safety review following local policy.'), ['fromUnknown' => $v('mr_metal_fragments') === 'unknown']);
        }

        foreach ($implants as $i) {
            $name = trim(($i->manufacturer ?: '').' '.($i->model ?: '')) ?: ($i->patient_description ?: __('Implant #:n', ['n' => $i->record_no]));
            $per = fn (string $id, ScreeningStatus $o, string $msg, string $res = 'verification') => $add($id, $o, $msg, [
                'key' => $id.'#'.$i->record_no, 'subject' => $i->record_no, 'resolution' => $res, 'sources' => [self::SOURCES['acr'], self::SOURCES['fda']],
            ]);
            if ($i->conflict) {
                $per('mri.conflict', ScreeningStatus::ClinicianReviewRequired, __(':name: conflicting information recorded (:note). Resolve it before any MR safety review.', ['name' => $name, 'note' => $i->conflict_note ?: __('no note')]));
            }
            if (! $i->isIdentified()) {
                $per('mri.implant_unidentified', ScreeningStatus::ClinicianReviewRequired, __(':name: not identified to the exact manufacturer and model. No MR safety status can be assigned; a generic description is never enough.', ['name' => $name]));

                continue;
            }
            if ($i->recorded_status === 'UNVERIFIED' || ! $i->hasDocumentation()) {
                $per('mri.status_undocumented', ScreeningStatus::ClinicianReviewRequired, __(':name: MR status not yet transcribed from official documentation (manufacturer labeling or a verified reference).', ['name' => $name]));

                continue;
            }
            if ($i->recorded_status === 'MR_UNSAFE') {
                $per('mri.mr_unsafe', ScreeningStatus::ClinicianReviewRequired, __(':name: documented as MR Unsafe. The MR exam cannot proceed in the app; the responsible physician must change the plan.', ['name' => $name]), 'blocked');

                continue;
            }
            if ($i->recorded_status === 'MR_CONDITIONAL' && (trim((string) $i->conditions) === '' || trim((string) $i->local_scanner) === '')) {
                $per('mri.conditions_incomplete', ScreeningStatus::ClinicianReviewRequired, __(':name: MR Conditional, but the labeled conditions and/or the local scanner were not recorded.', ['name' => $name]));

                continue;
            }
            if ($i->verification !== 'VERIFIED') {
                $per('mri.verification_pending', ScreeningStatus::ClinicianReviewRequired, __(':name: documented, awaiting verification by the MR safety team.', ['name' => $name]));

                continue;
            }
            if ($i->recorded_status === 'MR_CONDITIONAL') {
                // Verified conditional implant: the responsible radiologist still records an explicit decision.
                $per('mri.conditional_review', ScreeningStatus::ClinicianReviewRequired, __(':name: verified as MR Conditional. The responsible radiologist must record an explicit decision that the documented conditions can be met.', ['name' => $name]), 'decision');
            }
        }

        if ($case->contrast === 'iv_gadolinium') {
            // Experimental, not reviewed: no thresholds, doses or agent-specific criteria are provided.
            $add('gbca.experimental', ScreeningStatus::ClinicianReviewRequired, __('Gadolinium contrast ordered: this module is experimental (DRAFT, not clinically reviewed). Every gadolinium order needs an explicit radiologist decision; no thresholds or doses are provided.'), ['sources' => [self::SOURCES['gbca']]]);
            if ($v('gbca_prior_reaction') === 'yes') {
                $add('gbca.prior_reaction', ScreeningStatus::ClinicianReviewRequired, __('Prior reaction to MRI contrast reported: physician decision required.'), ['sources' => [self::SOURCES['gbca']]]);
            }
        }

        $status = ScreeningStatus::Complete;
        foreach ($f as $x) {
            $o = ScreeningStatus::from($x['outcome']);
            if ($o->severity() > $status->severity()) {
                $status = $o;
            }
        }

        $set = self::ruleSet();

        return [
            'status' => $status,
            'findings' => $f,
            'factStates' => ScreeningEngine::factStates($facts, $required, $conflicts),
            'egfr' => ['status' => 'not_applicable', 'reason' => __('not part of MRI implant screening'), 'equation' => null, 'value' => null, 'exact' => null, 'creatinine' => null, 'enteredAs' => null, 'observedOn' => null, 'maxAgeDays' => null],
            'ruleset' => ['id' => $set['id'], 'version' => $set['version'], 'status' => $set['status']],
            'implants' => $implants->map(fn ($i) => ['recordNo' => $i->record_no, 'revision' => $i->revision, 'verification' => $i->verification, 'recordedStatus' => $i->recorded_status])->all(),
        ];
    }
}
