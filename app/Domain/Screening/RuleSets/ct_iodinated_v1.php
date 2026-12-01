<?php

/*
 * CT adult iodinated IV contrast screening rule set — v1.
 *
 * STATUS: DRAFT — drafted by the coding agent from the ACR Manual on Contrast Media.
 * NOT clinically approved. Must be reviewed by the team radiologist (docs/REVIEW.md).
 * Thresholds live here only (never in prompts). No ethnicity-based rules. No institution policy is invented:
 * site-specific values (e.g. lab recency) come from the institution's settings and are flagged as demo placeholders.
 *
 * Rules tagged unknownRule fire on "unknown" answers; their outcome is set by institution policy
 * (INFORMATION_REQUIRED or CLINICIAN_REVIEW_REQUIRED — never clearance). eGFR thresholds compare full precision.
 *
 * Sprint 5: every CLINICIAN_REVIEW rule is mandatoryReview (an admin toggle cannot waive it); an explicit "unknown"
 * on ANY safety item produces a finding (never treated as negative); conflicting answers from different sources
 * produce a finding until staff confirm one value.
 *
 * Each rule: id, version, inputs, condition (callable on the evaluation context), outcome, message,
 * sources [sourceId, section], status, approvedBy, approvedAt.
 */

use App\Domain\Screening\ScreeningStatus as S;

$sources = [
    'allergic' => ['sourceId' => 'acr-contrast-allergic-like', 'section' => 'Allergic-like and physiologic reactions to intravascular iodinated contrast media — risk factors'],
    'premed' => ['sourceId' => 'acr-contrast-premedication', 'section' => 'Patient selection and preparation strategies — premedication'],
    'pcaki' => ['sourceId' => 'acr-contrast-pc-aki', 'section' => 'Post-contrast acute kidney injury in adults — risk factors and eGFR thresholds'],
    'metformin' => ['sourceId' => 'acr-contrast-metformin', 'section' => 'Metformin — patients with AKI or eGFR < 30'],
    'pregnancy' => ['sourceId' => 'acr-contrast-pregnancy', 'section' => 'Administration of contrast media to pregnant or potentially pregnant patients'],
    'egfr' => ['sourceId' => 'niddk-egfr-adults', 'section' => 'CKD-EPI 2021 creatinine equation (race-free), adults'],
];

$draft = ['status' => 'DRAFT', 'approvedBy' => null, 'approvedAt' => null, 'version' => '1.0.0-draft'];

return [
    'id' => 'ct-iodinated',
    'version' => 'v1',
    'title' => 'CT adult iodinated IV contrast pre-screening',
    'status' => 'DRAFT',
    'approvedBy' => null,
    'approvedAt' => null,
    'thresholds' => [
        'egfr_review_below' => 30,      // ACR: eGFR < 30 mL/min/1.73 m² — risk threshold for contrast-associated AKI
        'renal_screening_age_over' => 60, // ACR: age > 60 listed among risk factors that prompt renal function screening
        'adult_min_age' => 18,
    ],
    'rules' => [
        [
            'id' => 'scope.exam', 'inputs' => ['exam.modality', 'exam.contrast'],
            'condition' => fn ($c) => ! ($c['exam']['modality'] === 'CT' && $c['exam']['contrast'] === 'iv_iodinated'),
            'outcome' => S::OutOfScope,
            'message' => 'This rule set covers CT with IV iodinated contrast only.',
            'sources' => [],
        ] + $draft,
        [
            'id' => 'scope.adult', 'inputs' => ['patient.age'],
            'condition' => fn ($c) => $c['patient']['age'] < $c['t']['adult_min_age'], // lower bound of a partial birth date
            'outcome' => S::OutOfScope,
            'message' => 'Adult rule set; pediatric patients are out of scope and need local pediatric guidance.',
            'sources' => [$sources['egfr']],
        ] + $draft,
        [
            'id' => 'safety.urgent', 'inputs' => ['urgent_symptoms'],
            'condition' => fn ($c) => $c['v']('urgent_symptoms') === 'yes',
            'outcome' => S::UrgentHandoff,
            'message' => 'Urgent symptoms reported — tell the staff now / seek emergency care. Not handled by the queue.',
            'sources' => [],
        ] + $draft,
        [
            'id' => 'required.unanswered', 'inputs' => ['required checklist items'],
            'condition' => fn ($c) => $c['missing'] !== [],
            'outcome' => S::InformationRequired,
            'message' => 'Not answered (never assumed negative): :missing.',
            'sources' => [],
        ] + $draft,
        [
            'id' => 'facts.conflicting', 'inputs' => ['any safety item'],
            'condition' => fn ($c) => $c['conflicts'] !== [],
            'outcome' => S::InformationRequired,
            'message' => 'Conflicting answers from different sources (staff must confirm one value): :conflicts.',
            'sources' => [],
        ] + $draft,
        [
            'id' => 'required.unknown_answer', 'unknownRule' => true, 'inputs' => ['any safety item answered "unknown"'],
            'condition' => fn ($c) => $c['unknowns'] !== [],
            'outcome' => S::InformationRequired,
            'message' => 'Answered "unknown" (never treated as negative): :unknowns.',
            'sources' => [],
        ] + $draft,
        [
            'id' => 'allergy.prior_reaction', 'inputs' => ['prior_contrast_reaction'],
            'condition' => fn ($c) => $c['v']('prior_contrast_reaction') === 'yes',
            'outcome' => S::ClinicianReviewRequired, 'mandatoryReview' => true,
            'message' => 'Prior reaction to contrast reported. A prior allergic-like reaction to iodinated contrast is the strongest risk factor for another; premedication or alternatives are a physician decision.',
            'sources' => [$sources['allergic'], $sources['premed']],
        ] + $draft,
        [
            'id' => 'allergy.prior_reaction_unknown', 'unknownRule' => true, 'inputs' => ['prior_contrast_reaction'],
            'condition' => fn ($c) => $c['v']('prior_contrast_reaction') === 'unknown',
            'outcome' => S::InformationRequired,
            'message' => 'Unknown whether there was a prior contrast reaction.',
            'sources' => [$sources['allergic']],
        ] + $draft,
        [
            'id' => 'allergy.details_incomplete', 'unknownRule' => true, 'inputs' => ['prior_reaction_details', 'prior_reaction_severity'],
            'condition' => fn ($c) => $c['v']('prior_contrast_reaction') === 'yes'
                && (in_array($c['v']('prior_reaction_severity'), [null, 'unknown'], true) || $c['v']('prior_reaction_details') === null),
            'outcome' => S::InformationRequired,
            'message' => 'Prior reaction details incomplete (type/severity/agent unknown). Preserve the uncertainty; do not guess.',
            'sources' => [$sources['allergic']],
        ] + $draft,
        [
            'id' => 'renal.dialysis', 'inputs' => ['dialysis'],
            'condition' => fn ($c) => $c['v']('dialysis') === 'yes',
            'outcome' => S::ClinicianReviewRequired, 'mandatoryReview' => true,
            'message' => 'Patient on dialysis — needs clinician review.',
            'sources' => [$sources['pcaki']],
        ] + $draft,
        [
            'id' => 'renal.aki', 'inputs' => ['recent_aki'],
            'condition' => fn ($c) => $c['v']('recent_aki') === 'yes',
            'outcome' => S::ClinicianReviewRequired, 'mandatoryReview' => true,
            'message' => 'Acute kidney injury suspected or recent — eGFR is unreliable in AKI; needs clinician review.',
            'sources' => [$sources['pcaki']],
        ] + $draft,
        [
            'id' => 'renal.risk_without_recent_egfr', 'inputs' => ['patient.age', 'kidney_disease', 'diabetes', 'metformin', 'hypertension_treated', 'serum_creatinine'],
            'condition' => fn ($c) => $c['renalRiskFactors'] !== [] && $c['egfr']['status'] !== 'ok',
            'outcome' => S::InformationRequired,
            'message' => 'Renal risk factor(s) present (:risks) and no recent eGFR (:egfrStatus).',
            'sources' => [$sources['pcaki'], $sources['egfr']],
        ] + $draft,
        [
            'id' => 'renal.unknown_history', 'unknownRule' => true, 'inputs' => ['kidney_disease', 'dialysis'],
            'condition' => fn ($c) => in_array('unknown', [$c['v']('kidney_disease'), $c['v']('dialysis')], true) && $c['egfr']['status'] !== 'ok',
            'outcome' => S::InformationRequired,
            'message' => 'Renal history unknown and no recent eGFR.',
            'sources' => [$sources['pcaki']],
        ] + $draft,
        [
            'id' => 'renal.egfr_below_threshold', 'inputs' => ['serum_creatinine', 'patient.age', 'patient.sex'],
            'condition' => fn ($c) => $c['egfr']['status'] === 'ok' && $c['egfr']['exact'] < $c['t']['egfr_review_below'],
            'outcome' => S::ClinicianReviewRequired, 'mandatoryReview' => true,
            'message' => 'eGFR :egfr mL/min/1.73 m² is below 30 — needs clinician review.',
            'sources' => [$sources['pcaki'], $sources['egfr']],
        ] + $draft,
        [
            'id' => 'medication.metformin_renal', 'inputs' => ['metformin', 'recent_aki', 'serum_creatinine'],
            'condition' => fn ($c) => $c['v']('metformin') === 'yes'
                && ($c['v']('recent_aki') === 'yes' || ($c['egfr']['status'] === 'ok' && $c['egfr']['exact'] < $c['t']['egfr_review_below'])),
            'outcome' => S::ClinicianReviewRequired, 'mandatoryReview' => true,
            'message' => 'Metformin with AKI or eGFR < 30 — clinician must review per ACR guidance. The system gives no medication advice.',
            'sources' => [$sources['metformin']],
        ] + $draft,
        [
            'id' => 'pregnancy.possible', 'inputs' => ['pregnancy'],
            'condition' => fn ($c) => $c['patient']['sex'] !== 'M' && $c['v']('pregnancy') === 'yes',
            'outcome' => S::ClinicianReviewRequired, 'mandatoryReview' => true,
            'message' => 'Possible pregnancy — needs clinician review.',
            'sources' => [$sources['pregnancy']],
        ] + $draft,
        [
            'id' => 'pregnancy.unknown', 'unknownRule' => true, 'inputs' => ['pregnancy'],
            'condition' => fn ($c) => $c['patient']['sex'] !== 'M' && $c['v']('pregnancy') === 'unknown',
            'outcome' => S::InformationRequired,
            'message' => 'Pregnancy status unknown.',
            'sources' => [$sources['pregnancy']],
        ] + $draft,
    ],
];
