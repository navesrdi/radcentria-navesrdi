<?php

namespace App\Domain\Cases;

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
                'type' => 'tri', 'patient' => true, 'safety' => true, 'required' => true, 'femaleOnly' => true, 'group' => 'Pregnancy',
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

    /** Patient-facing questions applicable to this patient, in order. */
    public static function patientQuestions(Patient $patient): array
    {
        return collect(self::all())
            ->filter(fn ($d) => $d['patient'])
            ->reject(fn ($d) => ($d['femaleOnly'] ?? false) && $patient->sex === 'M')
            ->all();
    }

    /** Required keys for this patient (unknown is an acceptable answer; missing is not). */
    public static function requiredKeys(Patient $patient): array
    {
        return collect(self::all())
            ->filter(fn ($d) => $d['required'])
            ->reject(fn ($d) => ($d['femaleOnly'] ?? false) && $patient->sex === 'M')
            ->keys()
            ->all();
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
