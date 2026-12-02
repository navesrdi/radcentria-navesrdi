<?php

namespace App\Domain\Demo;

use App\Domain\AfterSign\AfterSignService;
use App\Domain\AfterSign\RecommendationExtractor;
use App\Domain\AfterSign\SyntheticReports;
use App\Domain\Audit\AuditLogger;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Protocols\ExamCatalog;
use App\Domain\Protocols\ModalityLibrary;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\CaseState;
use App\Domain\Workflow\WorkflowEngine;
use App\Domain\Workflow\WorkflowPolicy;
use App\Enums\Role;
use App\Enums\WorkflowPreset;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\Patient;
use App\Models\Protocol;
use App\Models\ReportVersion;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Builds synthetic demo scenarios. Advancing a case always goes through the real WorkflowEngine
 * as the institution's demo users, so seeded states are reachable states.
 */
class ScenarioFactory
{
    public const PROTOCOLS = [
        ['code' => 'CT-AP-IV', 'name' => 'CT abdomen and pelvis with IV contrast (portal venous phase)', 'body_region' => 'Abdomen/Pelvis', 'contrast' => 'iv_iodinated', 'standing_eligible' => true,
            'indications' => 'Demo protocol — synthetic. General abdominal/pelvic evaluation where IV contrast is indicated.'],
        ['code' => 'CT-AP-NC', 'name' => 'CT abdomen and pelvis without contrast', 'body_region' => 'Abdomen/Pelvis', 'contrast' => 'none', 'standing_eligible' => true,
            'indications' => 'Demo protocol — synthetic. Non-contrast alternative (e.g. when IV contrast is not appropriate per radiologist).'],
        ['code' => 'CT-HEAD-NC', 'name' => 'CT head without contrast', 'body_region' => 'Head', 'contrast' => 'none', 'standing_eligible' => true,
            'indications' => 'Demo protocol — synthetic. Head CT without contrast.'],
    ];

    public function __construct(private readonly WorkflowEngine $engine, private readonly FactService $facts) {}

    public function seedProtocols(Institution $institution): void
    {
        foreach (self::PROTOCOLS as $p) {
            Protocol::create($p + [
                'institution_id' => $institution->id,
                'modality' => 'CT',
                'notes' => 'Acquisition parameters: site-defined — not provided.',
                'status' => 'APPROVED',
                'is_synthetic' => true,
            ]);
        }
        // Multimodality structure: synthetic DRAFT placeholders (never selectable, never used by Marie).
        foreach (ModalityLibrary::PLACEHOLDERS as $p) {
            Protocol::create($p + [
                'institution_id' => $institution->id,
                'indications' => ModalityLibrary::PLACEHOLDER_INDICATION,
                'notes' => ModalityLibrary::PLACEHOLDER_NOTES,
                'status' => 'DRAFT',
                'standing_eligible' => false,
                'is_synthetic' => true,
            ]);
        }
    }

    /** Demo staff for a role: the fixed seed identity (sandbox key null) or the visitor's own sandbox identity. */
    public function staff(Institution $institution, Role $role, ?string $sandboxKey = null): ?User
    {
        return User::where('institution_id', $institution->id)->where('role', $role)->where('is_demo', true)
            ->when($sandboxKey === null, fn ($q) => $q->whereNull('sandbox_key'), fn ($q) => $q->where('sandbox_key', $sandboxKey))
            ->orderBy('id')->first();
    }

    public function createPatient(Institution $institution, string $name, string $birthDate, string $sex, ?User $user = null): Patient
    {
        return Patient::create([
            'institution_id' => $institution->id,
            'user_id' => $user?->id,
            'mrn' => 'SYN-'.strtoupper(Str::random(6)),
            'name' => $name,
            'birth_date' => $birthDate,
            'sex' => $sex,
            'is_synthetic' => true,
        ]);
    }

    public function createCase(Institution $institution, Patient $patient, string $scenario, bool $sandbox = false, string $exam = 'CT-AP-IV', ?string $sandboxKey = null): ImagingCase
    {
        $def = ExamCatalog::get($exam) ?? throw new \InvalidArgumentException("Unknown exam {$exam}");
        [$name, $contrast, $indication] = [$def['name'], $def['contrast'], $def['indication']];

        $case = new ImagingCase([
            'institution_id' => $institution->id,
            'patient_id' => $patient->id,
            'reference' => 'RC-'.now()->format('ymd').'-'.strtoupper(Str::random(5)),
            'exam_code' => $exam,
            'exam_name' => $name,
            'modality' => $def['modality'],
            'contrast' => $contrast,
            'body_region' => $def['region'],
            'clinical_indication' => $indication,
            'scheduled_at' => now()->addDay()->setTime(10, 0),
            'preset' => $institution->preset,
            'assigned_nurse_id' => $this->staff($institution, Role::Nurse, $sandboxKey)?->id,
            'assigned_technologist_id' => $this->staff($institution, Role::Technologist, $sandboxKey)?->id,
            'assigned_radiologist_id' => $this->staff($institution, Role::Radiologist, $sandboxKey)?->id,
            'is_sandbox' => $sandbox || $sandboxKey !== null,
            'sandbox_key' => $sandboxKey,
            'scenario' => $scenario,
        ]);
        $case->state = CaseState::Draft;
        $case->version = 1;
        $case->save();

        return $case;
    }

    /** Patient answers for the hero scenario: prior reaction with incomplete details. */
    public static function heroAnswers(string $sex): array
    {
        $a = [
            ['key' => 'prior_contrast_reaction', 'value' => 'yes'],
            ['key' => 'prior_reaction_details', 'value' => 'I got hives and itching after a CT scan about 10 years ago. I don\'t remember the name of the dye or how it was treated.'],
            ['key' => 'kidney_disease', 'value' => 'no'],
            ['key' => 'dialysis', 'value' => 'no'],
            ['key' => 'diabetes', 'value' => 'no'],
            ['key' => 'metformin', 'value' => 'no'],
            ['key' => 'hypertension_treated', 'value' => 'yes'],
        ];
        $a[] = ['key' => 'pregnancy', 'value' => 'no']; // asked to everyone (never inferred from sex)

        return $a;
    }

    /** MRI safety example: an implant the patient cannot identify (synthetic). */
    public static function mriAnswers(string $sex): array
    {
        $a = [
            ['key' => 'mr_implant', 'value' => 'yes'],
            ['key' => 'mr_implant_description', 'value' => 'A stimulator was placed in my back after spine surgery in 2019. I don\'t know the brand. I think I have a card at home.'],
            ['key' => 'mr_metal_fragments', 'value' => 'no'],
        ];
        $a[] = ['key' => 'pregnancy', 'value' => 'no']; // asked to everyone (never inferred from sex)

        return $a;
    }

    public static function routineAnswers(string $sex): array
    {
        $a = array_map(fn ($k) => ['key' => $k, 'value' => 'no'],
            ['prior_contrast_reaction', 'kidney_disease', 'dialysis', 'diabetes', 'metformin', 'hypertension_treated']);
        $a[] = ['key' => 'pregnancy', 'value' => 'no']; // asked to everyone (never inferred from sex)

        return $a;
    }

    /** Patient answers + submit (through the engine, as the patient or as a proxy when the patient has no portal account). */
    public function submitIntake(ImagingCase $case, array $answers): ImagingCase
    {
        $patientUser = $case->patient->user;
        $this->facts->record($case, $patientUser, FactSource::PatientReported, $answers, $case->version, $patientUser ? null : 'Pre-registration form (synthetic)');
        $case->refresh();

        if ($patientUser) {
            return $this->engine->perform($case, 'submit_intake', $patientUser, [], $case->version);
        }

        // Routine patient without a portal account: intake captured on a (synthetic) pre-registration form.
        return $this->forceSubmit($case);
    }

    private function forceSubmit(ImagingCase $case): ImagingCase
    {
        ImagingCase::where('id', $case->id)->update([
            'state' => CaseState::IntakeSubmitted->value,
            'intake_submitted_at' => now(),
            'version' => $case->version + 1,
        ]);
        $case->refresh();
        AuditLogger::record('workflow.submit_intake', null, $case, ['state'], CaseState::Draft->value, CaseState::IntakeSubmitted->value);
        app(ScreeningEngine::class)->evaluateAndStore($case);

        return $case;
    }

    /** Nurse validates every patient-reported item (preserving uncertainty) and adds a lab. */
    public function nurseValidate(ImagingCase $case, ?float $creatinine, int $labDaysAgo = 10, bool $complete = true): ImagingCase
    {
        $nurse = User::find($case->assigned_nurse_id);
        $case = $this->engine->perform($case, 'start_nursing_review', $nurse, [], $case->version);

        $items = [];
        foreach ($this->facts->current($case) as $key => $fact) {
            if ($fact->source_type === FactSource::PatientReported) {
                $items[] = ['key' => $key, 'value' => $fact->value, 'supersedes_id' => $fact->id, 'note' => 'Confirmed with patient at intake desk'];
            }
        }
        if (isset($this->facts->current($case)['prior_contrast_reaction']) && $this->facts->current($case)['prior_contrast_reaction']->value === 'yes') {
            $items[] = ['key' => 'prior_reaction_severity', 'value' => 'unknown', 'note' => 'Patient unsure of severity/treatment; no outside records available'];
        }
        if ($creatinine !== null) {
            $items[] = ['key' => 'serum_creatinine', 'value' => $creatinine, 'unit' => 'mg/dL', 'observed_on' => now()->subDays($labDaysAgo)->toDateString(), 'note' => 'Synthetic outpatient lab'];
        }
        $this->facts->record($case, $nurse, FactSource::StaffConfirmed, $items, $case->version);
        $case->refresh();

        return $complete ? $this->engine->perform($case, 'complete_nursing_review', $nurse, [], $case->version) : $case;
    }

    public function technologistEscalate(ImagingCase $case): ImagingCase
    {
        $tech = User::find($case->assigned_technologist_id);
        $protocol = Protocol::where('institution_id', $case->institution_id)->where('code', 'CT-AP-IV')->first();
        $case = $this->engine->perform($case, 'select_protocol', $tech, ['protocol_id' => $protocol->id], $case->version);

        return $this->engine->perform($case, 'escalate', $tech, [
            'reason' => 'Safety check blocked: prior reaction to contrast with incomplete details.',
            'question' => 'Patient reports hives after a contrast CT ~10 years ago; agent and treatment unknown. Proceed with CT-AP-IV as scheduled, modify the protocol, or request more information?',
        ], $case->version);
    }

    /** Full demo seed for one institution. */
    public function seedInstitution(Institution $institution): void
    {
        $this->seedProtocols($institution);
        $br = $institution->preset === WorkflowPreset::StandingProtocol;
        $patientUser = $this->staff($institution, Role::Patient);

        // 1. Hero case — the patient completes pre-screening live in the demo.
        $hero = $this->createPatient($institution, $patientUser->name, $br ? '1968-04-12' : '1961-09-03', $br ? 'F' : 'M', $patientUser);
        $this->createCase($institution, $hero, 'hero');

        // 2. Routine case — no flags; still follows the preset.
        $routine = $this->createPatient($institution, $br ? 'Lucas Teste' : 'Riley Example', $br ? '1985-02-20' : '1990-07-15', $br ? 'M' : 'F');
        $c = $this->createCase($institution, $routine, 'routine');
        $this->submitIntake($c, self::routineAnswers($routine->sex));

        // 3. Worked example already advanced through the workflow (so every role has something to open).
        $ex = $this->createPatient($institution, $br ? 'Beatriz Amostra' : 'Alex Placeholder', $br ? '1972-11-30' : '1958-01-22', $br ? 'F' : 'M');
        $c = $this->createCase($institution, $ex, 'worked_example');
        $c = $this->submitIntake($c, self::heroAnswers($ex->sex));
        $c = $this->nurseValidate($c, $br ? 0.9 : 1.1);
        if ($br) {
            $this->technologistEscalate($c); // standing: technologist hits the exception -> radiologist
        }
        // physician-first: stays in PROTOCOL_REVIEW, in the radiologist's queue.

        // 5. MRI safety example (Sprint 5): MRI brain, the patient reports an implant they cannot identify. Pre-screening
        //    submitted; the nurse verifies and records it in the MRI Safety Navigator; nothing is ever cleared automatically.
        $mr = $this->createPatient($institution, $br ? 'Rafael Implante' : 'Jordan Implant', $br ? '1979-05-08' : '1975-10-14', 'M');
        $this->submitIntake($this->createCase($institution, $mr, 'mri_example', exam: 'MR-BRAIN-NC'), self::mriAnswers('M'));

        // 4. AfterSign example: a routine case taken through the real workflow to COMPLETE, with a signed synthetic
        //    report and draft recommendations awaiting the radiologist's review (deterministic rules, no AI call).
        if (AfterSignService::enabled()) {
            $as = $this->createPatient($institution, $br ? 'Joana Seguimento' : 'Casey Followup', $br ? '1966-06-18' : '1963-03-09', $br ? 'F' : 'M');
            $this->seedAfterSignExample($this->createCase($institution, $as, 'aftersign_example'));
        }
    }

    public function seedAfterSignExample(ImagingCase $case): ImagingCase
    {
        $case = $this->submitIntake($case, self::routineAnswers($case->patient->sex));
        $case = $this->nurseValidate($case, 0.8, 5);
        $tech = User::find($case->assigned_technologist_id);
        $rad = User::find($case->assigned_radiologist_id);
        $protocol = Protocol::where('institution_id', $case->institution_id)->where('code', 'CT-AP-IV')->first();
        $actor = WorkflowPolicy::for($case)->protocolActor() === Role::Radiologist ? $rad : $tech;
        $case = $this->engine->perform($case, 'select_protocol', $actor, ['protocol_id' => $protocol->id, 'reason' => 'Routine: no screening flags (synthetic demo).'], $case->version);
        $case = $this->engine->perform($case, 'confirm_safety_check', $tech, [], $case->version);
        $case = $this->engine->perform($case, 'record_acquisition', $tech, ['note' => 'Portal venous phase (synthetic)'], $case->version);
        $case = $this->engine->perform($case, 'close_case', $tech, [], $case->version);

        $report = ReportVersion::create([
            'imaging_case_id' => $case->id, 'version' => 1, 'status' => 'final',
            'body' => SyntheticReports::CT_AP_FOLLOWUP, 'author_id' => $rad->id, 'signed_at' => now(),
        ]);
        AuditLogger::record('report.final', $rad, $case, ['report_v1']);
        $items = app(RecommendationExtractor::class)->rules($report->body);
        foreach ($items as $it) {
            FollowupItem::create($it + ['imaging_case_id' => $case->id, 'report_version_id' => $report->id, 'origin' => 'offline_rules', 'status' => 'AWAITING_REVIEW']);
        }
        $report->update(['extraction_status' => $items ? 'extracted' : 'none_found', 'extraction_origin' => 'offline_rules']);

        return $case;
    }
}
