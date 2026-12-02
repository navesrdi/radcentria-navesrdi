<?php

namespace App\Domain\Cases;

use App\Models\ImagingCase;
use App\Models\Patient;

/**
 * Structured CT iodinated-contrast pre-screening checklist.
 * "unknown" is an explicit answer; a missing fact means "not answered" — never a negative.
 */
class FactCatalog
{
    public const TRI = ['yes', 'no', 'unknown'];

    /**
     * @return array<string, array{label:string, question:?string, type:string, options?:list<string>, unit?:string, patient:bool, safety:bool, required:bool, femaleOnly?:bool, group:string}>
     */
    public static function all(): array
    {
        return [
            'prior_contrast_reaction' => [
                'label' => 'Prior reaction to contrast',
                'question' => 'Have you ever had a reaction (for example hives, itching, swelling or trouble breathing) after receiving contrast dye for a CT scan or X-ray?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'Allergic-like reactions',
            ],
            'prior_reaction_details' => [
                'label' => 'Prior reaction details',
                'question' => 'What happened, roughly when, and how was it treated? It is fine to say you do not remember.',
                'type' => 'text', 'patient' => true, 'safety' => true, 'required' => false, 'group' => 'Allergic-like reactions',
            ],
            'prior_reaction_severity' => [
                'label' => 'Prior reaction severity (staff)',
                'question' => null,
                'type' => 'choice', 'options' => ['mild', 'moderate', 'severe', 'unknown'],
                'patient' => false, 'safety' => true, 'required' => false, 'group' => 'Allergic-like reactions',
            ],
            'kidney_disease' => [
                'label' => 'History of kidney disease',
                'question' => 'Have you ever been told you have kidney disease, a kidney transplant, only one kidney, or kidney surgery or kidney cancer?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'Kidney function',
            ],
            'dialysis' => [
                'label' => 'On dialysis',
                'question' => 'Are you on dialysis?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'Kidney function',
            ],
            'recent_aki' => [
                'label' => 'Acute kidney injury suspected or recent (staff)',
                'question' => null,
                'type' => 'tri', 'patient' => false, 'safety' => true, 'required' => false, 'group' => 'Kidney function',
            ],
            'diabetes' => [
                'label' => 'Diabetes',
                'question' => 'Do you have diabetes?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'Kidney function',
            ],
            'metformin' => [
                'label' => 'Takes metformin',
                'question' => 'Do you take metformin (a diabetes medicine, sometimes sold as Glucophage)?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'Medications',
            ],
            'hypertension_treated' => [
                'label' => 'Treated high blood pressure',
                'question' => 'Do you take medicine for high blood pressure?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'Kidney function',
            ],
            'pregnancy' => [
                'label' => 'Possible pregnancy',
                'question' => 'Is there any chance you could be pregnant?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'Pregnancy',
                // Asked to everyone: never inferred from administrative sex or gender, name or appearance (release candidate UX).
                'why' => 'We ask everyone, because it cannot be assumed from sex or gender. If it cannot apply to you, answer "No".',
                'modalities' => ['CT', 'MR'],
            ],
            // ---- MRI safety (Sprint 5, DRAFT; ACR Manual on MR Safety). The patient's words are never a classification.
            'mr_implant' => [
                'label' => 'Implant, device or metal in the body',
                'question' => 'Do you have any implant, device or metal in your body (for example a pacemaker, defibrillator, stent, clip, pump, nerve stimulator, cochlear implant, joint replacement, piercing that cannot be removed, or metal fragments)?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'MRI safety', 'modalities' => ['MR'],
                'why' => 'Some implants and devices can heat up, move or stop working near the MRI magnet. The team checks each one with its official documentation.',
            ],
            'mr_implant_description' => [
                'label' => 'What the patient knows about the implant',
                'question' => 'If yes or not sure: what do you know about it (what it is, where it is, when it was placed, and whether you have an implant card or documents)? It is fine to say you do not know.',
                'type' => 'text', 'patient' => true, 'safety' => true, 'required' => false, 'group' => 'MRI safety', 'modalities' => ['MR'],
            ],
            'mr_metal_fragments' => [
                'label' => 'Possible metal fragments (injury or metalwork)',
                'question' => 'Have you ever had an injury with metal (especially to the eyes), or worked with metal grinding, cutting or welding?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'MRI safety', 'modalities' => ['MR'],
                'why' => 'Small metal pieces can move in the magnetic field. The team decides, following local policy, whether more checks are needed.',
            ],
            'gbca_prior_reaction' => [
                'label' => 'Prior reaction to MRI contrast (gadolinium)',
                'question' => 'Have you ever had a reaction after receiving contrast for an MRI?',
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'group' => 'MRI contrast', 'modalities' => ['MR'], 'contrastOnly' => 'iv_gadolinium',
            ],
            'clinical_sex' => [
                'label' => 'Sex for clinical calculations (staff)',
                'question' => null,
                'type' => 'choice', 'options' => ['female', 'male', 'unknown'],
                'patient' => false, 'safety' => true, 'required' => false, 'group' => 'Labs',
            ],
            'serum_creatinine' => [
                'label' => 'Serum creatinine',
                'question' => null,
                'type' => 'lab', 'unit' => 'mg/dL', 'patient' => false, 'safety' => true, 'required' => false, 'group' => 'Labs',
            ],
            'urgent_symptoms' => [
                'label' => 'Urgent symptoms reported',
                'question' => null,
                'type' => 'tri', 'patient' => false, 'safety' => true, 'required' => false, 'group' => 'Safety',
            ],
            'consent_status' => [
                'label' => 'Documented consent decision (staff)',
                'question' => null,
                'type' => 'choice', 'options' => ['given', 'refused', 'withdrawn'],
                'patient' => false, 'safety' => false, 'required' => false, 'group' => 'Consent', 'modalities' => ['CT', 'MR'],
            ],
            'prior_imaging' => [
                'label' => 'Prior imaging (external record)',
                'question' => null,
                'type' => 'text', 'patient' => false, 'safety' => false, 'required' => false, 'group' => 'History',
            ],
            'staff_note' => [
                'label' => 'Staff note',
                'question' => null,
                'type' => 'text', 'patient' => false, 'safety' => false, 'required' => false, 'group' => 'Notes',
            ],
        ];
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    public static function exists(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    public static function isSafety(string $key): bool
    {
        return (bool) (self::all()[$key]['safety'] ?? false);
    }

    /** Does this item apply to the exam? Items without "modalities" belong to the CT iodinated checklist. */
    public static function appliesTo(array $def, string $modality, ?string $contrast = null): bool
    {
        if (! in_array($modality, $def['modalities'] ?? ['CT'], true)) {
            return false;
        }

        return ! isset($def['contrastOnly']) || $def['contrastOnly'] === $contrast;
    }

    /** Patient-facing questions applicable to this patient and exam, in order. */
    public static function patientQuestions(Patient $patient, string $modality = 'CT', ?string $contrast = null): array
    {
        return collect(self::all())
            ->filter(fn ($d) => $d['patient'] && self::appliesTo($d, $modality, $contrast))
            ->sortBy(fn ($d) => $d['group'] === 'Pregnancy' ? 1 : 0) // stable: the exam's own topics first, pregnancy last
            ->all();
    }

    /** Required keys for this patient and exam (unknown is an acceptable answer; missing is not). */
    public static function requiredKeys(Patient $patient, string $modality = 'CT', ?string $contrast = null): array
    {
        return collect(self::all())
            ->filter(fn ($d) => $d['required'] && self::appliesTo($d, $modality, $contrast))
            ->keys()
            ->all();
    }

    public static function patientQuestionsFor(ImagingCase $case): array
    {
        return self::patientQuestions($case->patient, $case->modality, $case->contrast);
    }

    public static function requiredKeysFor(ImagingCase $case): array
    {
        return self::requiredKeys($case->patient, $case->modality, $case->contrast);
    }

    /** Validate and normalize a value for a key. Returns null if invalid. */
    public static function normalize(string $key, mixed $value): ?string
    {
        $def = self::get($key);
        if (! $def || $value === null) {
            return null;
        }
        $v = trim((string) $value);

        return match ($def['type']) {
            'tri' => in_array(strtolower($v), self::TRI, true) ? strtolower($v) : null,
            'choice' => in_array(strtolower($v), $def['options'], true) ? strtolower($v) : null,
            'lab' => is_numeric($v) && (float) $v > 0 && (float) $v < 3000 ? (string) (0 + $v) : null,
            'text' => $v === '' ? null : mb_substr($v, 0, 1000),
            default => null,
        };
    }
}
