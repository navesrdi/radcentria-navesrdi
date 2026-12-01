<?php

namespace App\Http\Controllers\Staff;

use App\Domain\Cases\CaseAccess;
use App\Domain\Cases\FactService;
use App\Domain\Evidence\EvidenceCatalog;
use App\Domain\Mri\MriSafetyService;
use App\Domain\Screening\ScreeningEngine;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\WorkflowEngine;
use App\Http\Controllers\Controller;
use App\Models\EvidenceSource;
use App\Models\ImagingCase;
use App\Models\MriImplant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** MRI Safety Navigator (Sprint 5): professional, manual, auditable. No automated external lookup exists. */
class MriSafetyController extends Controller
{
    public function show(Request $request, ImagingCase $case, ClinicalGuard $guard, WorkflowEngine $engine, FactService $facts): Response
    {
        $user = $request->user();
        abort_unless(CaseAccess::canView($user, $case) && $user->role->isStaff(), 403);
        abort_unless($case->modality === 'MR', 404);
        $case->loadMissing('patient', 'institution');
        $result = app(ScreeningEngine::class)->evaluate($case);
        $current = $facts->current($case);
        $implants = MriImplant::where('imaging_case_id', $case->id)->orderBy('record_no')->orderBy('revision')->get();

        return Inertia::render('staff/mri-safety', [
            'case' => ['id' => $case->id, 'reference' => $case->reference, 'examName' => __($case->exam_name), 'patient' => $case->patient->name,
                'state' => $case->state->value, 'stateLabel' => $case->state->label(), 'version' => $case->version, 'contrast' => $case->contrast],
            'patientReport' => [
                'implant' => $current['mr_implant']->value ?? null,
                'description' => $current['mr_implant_description']->value ?? null,
                'metal' => $current['mr_metal_fragments']->value ?? null,
            ],
            'screening' => ['status' => $result['status']->value, 'statusLabel' => $result['status']->label(), 'ruleset' => $result['ruleset']],
            'blockers' => $guard->progressionBlockers($case, $result),
            'implants' => $implants->where('status', 'active')->values()->map(fn ($i) => $this->row($i)),
            'history' => $implants->where('status', '!=', 'active')->values()->map(fn ($i) => $this->row($i)),
            'canEdit' => in_array($user->role, MriSafetyService::EDITOR_ROLES, true) && ! $case->state->isTerminal(),
            'canVerify' => in_array($user->role, MriSafetyService::VERIFIER_ROLES, true) && ! $case->state->isTerminal(),
            'referAction' => collect($engine->availableActions($case, $user))->firstWhere('name', 'refer_mr_safety'),
            'sources' => EvidenceSource::where('modality', 'MR')->orderBy('id')->get()->map(fn ($s) => EvidenceCatalog::card($s))->values(),
            'options' => ['categories' => MriImplant::CATEGORIES, 'statuses' => MriImplant::STATUSES, 'matchTypes' => MriImplant::MATCH_TYPES, 'docKinds' => MriSafetyService::DOC_KINDS],
        ]);
    }

    public function store(Request $request, ImagingCase $case, MriSafetyService $mri): RedirectResponse
    {
        $data = $this->validated($request);
        $mri->add($case, $request->user(), $data, (int) $data['version']);

        return back()->with('success', __('Implant record saved. It is not verified until the MR safety team verifies it.'));
    }

    public function revise(Request $request, ImagingCase $case, MriImplant $implant, MriSafetyService $mri): RedirectResponse
    {
        abort_unless($implant->imaging_case_id === $case->id, 404);
        $data = $this->validated($request);
        $mri->revise($case, $implant, $request->user(), $data, (int) $data['version']);

        return back()->with('success', __('New revision saved. Any previous verification no longer applies.'));
    }

    public function remove(Request $request, ImagingCase $case, MriImplant $implant, MriSafetyService $mri): RedirectResponse
    {
        abort_unless($implant->imaging_case_id === $case->id, 404);
        $data = $request->validate(['version' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:500']]);
        $mri->remove($case, $implant, $request->user(), $data['reason'], (int) $data['version']);

        return back()->with('success', __('Implant record removed (kept in the history).'));
    }

    public function verify(Request $request, ImagingCase $case, MriImplant $implant, MriSafetyService $mri): RedirectResponse
    {
        abort_unless($implant->imaging_case_id === $case->id, 404);
        $data = $request->validate(['version' => ['required', 'integer'], 'note' => ['required', 'string', 'max:1000'], 'conditions_checked' => ['nullable', 'boolean']]);
        $mri->verify($case, $implant, $request->user(), $data['note'], (int) $data['version'], (bool) ($data['conditions_checked'] ?? false));

        return back()->with('success', __('Verification recorded with your name. The deterministic checks were re-run.'));
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'version' => ['required', 'integer'],
            'category' => ['nullable', 'string', 'max:32'],
            'patient_description' => ['nullable', 'string', 'max:1000'],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'catalog_ref' => ['nullable', 'string', 'max:255'],
            'components' => ['nullable', 'string', 'max:1000'],
            'body_location' => ['nullable', 'string', 'max:255'],
            'implanted_on' => ['nullable', 'string', 'max:32'],
            'match_type' => ['nullable', 'string'],
            'recorded_status' => ['nullable', 'string'],
            'conditions' => ['nullable', 'string', 'max:2000'],
            'local_scanner' => ['nullable', 'string', 'max:1000'],
            'documentation' => ['nullable', 'array', 'max:10'],
            'documentation.*.title' => ['nullable', 'string', 'max:255'],
            'documentation.*.url' => ['nullable', 'string', 'max:500'],
            'documentation.*.kind' => ['nullable', 'string'],
            'documentation.*.accessedOn' => ['nullable', 'string'],
            'conflict' => ['nullable', 'boolean'],
            'conflict_note' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    private function row(MriImplant $i): array
    {
        return [
            'id' => $i->id, 'recordNo' => $i->record_no, 'revision' => $i->revision, 'status' => $i->status,
            'category' => $i->category, 'patientDescription' => $i->patient_description, 'manufacturer' => $i->manufacturer, 'model' => $i->model,
            'catalogRef' => $i->catalog_ref, 'components' => $i->components, 'bodyLocation' => $i->body_location, 'implantedOn' => $i->implanted_on,
            'matchType' => $i->match_type, 'recordedStatus' => $i->recorded_status, 'conditions' => $i->conditions, 'localScanner' => $i->local_scanner,
            'documentation' => $i->documentation ?? [], 'conflict' => $i->conflict, 'conflictNote' => $i->conflict_note,
            'verification' => $i->verification, 'verifiedBy' => $i->verifier?->name, 'verifiedAt' => $i->verified_at?->toIso8601String(),
            'verificationNote' => $i->verification_note, 'author' => $i->author?->name, 'updatedAt' => $i->updated_at?->toIso8601String(),
            'missing' => MriSafetyService::missingForVerification($i),
        ];
    }
}
