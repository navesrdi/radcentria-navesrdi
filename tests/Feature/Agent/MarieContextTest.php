<?php

use App\Domain\Agent\AgentRunner;
use App\Domain\Agent\AgentTools;
use App\Domain\Demo\ScenarioFactory;
use App\Models\AgentRun;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\Protocol;
use Illuminate\Support\Facades\Http;

/*
 * Release-candidate audit, block 2: Marie's case context comes from canonical sources — the real modality, region,
 * contrast type, safety context and rule set of THIS case — never reused from CT iodinated contrast for an MRI. An
 * inconsistent context gets a deterministic answer of uncertainty with human review, without calling the model.
 */

beforeEach(function () {
    seedDemo();
    config(['radcentria.ai.api_key' => null]);
});

function rcExamCase(string $exam, string $slug = 'demo-sp'): ImagingCase
{
    $inst = Institution::where('slug', $slug)->firstOrFail();
    $f = app(ScenarioFactory::class);
    $patient = $f->createPatient($inst, 'Synthetic Context Patient', '1970-05-05', 'F');

    return $f->createCase($inst, $patient, 'context_'.strtolower($exam), exam: $exam);
}

dataset('exams', [
    'CT without contrast' => ['CT-HEAD-NC', 'CT', 'Head', 'no contrast', 'CT without contrast', 'ct-iodinated'],
    'CT with iodinated contrast' => ['CT-AP-IV', 'CT', 'Abdomen/Pelvis', 'IV iodinated contrast', 'CT iodinated contrast screening', 'ct-iodinated'],
    'MRI without contrast' => ['MR-BRAIN-NC', 'MR', 'Head', 'no contrast', 'MRI safety screening (implants and devices); no contrast ordered', 'mri-safety'],
    'MRI with gadolinium' => ['MR-BRAIN-GAD', 'MR', 'Head', 'IV gadolinium contrast', 'MRI safety screening (implants and devices) and gadolinium contrast review', 'mri-safety'],
]);

it('gives Marie the real modality, region, contrast type, safety context and rule set', function (string $exam, string $modality, string $region, string $contrast, string $safety, string $ruleset) {
    $case = rcExamCase($exam);
    $tools = app(AgentTools::class);
    [$ctx] = $tools->caseContext($case, 'radiologist');
    expect($ctx['modality'])->toBe($modality)->and($ctx['region'])->toBe($region)->and($ctx['contrast'])->toBe($contrast)
        ->and($ctx['safetyContext'])->toContain($safety)->and($ctx['ruleSet'])->toStartWith($ruleset)
        ->and($ctx['contextConsistent'])->toBeTrue();
    [$ctxP] = $tools->caseContext($case, 'patient');
    expect($ctxP['contrast'])->toBe($contrast)->and($ctxP)->not->toHaveKey('openBlockers')->not->toHaveKey('caseVersion');

    [$ev, $label, $detail] = $tools->evaluate($case);
    expect($ev['ruleSet'])->toStartWith($ruleset)->and($ev['modality'])->toBe($modality)->and($ev['contrast'])->toBe($contrast)
        ->and($label)->toBe('Evaluated rule set')->and($detail)->toStartWith($ruleset);
    if ($modality === 'MR') {
        expect(json_encode([$ctx, $ev]))->not->toContain('ct-iodinated')->not->toContain('iodinated');
    }
})->with('exams');

it('pins the modality-specific rule set on the run and never shows it in the default answer', function () {
    $case = rcExamCase('MR-BRAIN-GAD');
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    $state = $this->postJson(route('agent.start', $case), ['message' => 'What is pending before this MRI?'])->assertOk()->json();
    $run = AgentRun::find($state['id']);
    expect($run->ruleset_version)->toBe('mri-safety@v1')
        ->and($state['final']['answer'] ?? '')->not->toContain('ct-iodinated')->not->toContain('mri-safety')->not->toContain('claude-');
});

it('answers with uncertainty and human review, without calling the model, when the case context is inconsistent', function () {
    config(['radcentria.ai.api_key' => 'test-key']);
    Http::fake(['api.anthropic.com/*' => Http::response([], 500)]);
    $case = rcExamCase('MR-BRAIN-GAD');
    ImagingCase::where('id', $case->id)->update(['contrast' => 'iv_iodinated']); // corrupted record: MRI with iodinated contrast
    expect(AgentTools::contextIssues($case->refresh()))->toContain('MRI exam recorded with iodinated contrast');

    $state = $this->actingAs(demoUser('demo-sp', 'radiologist'))->postJson(route('agent.start', $case), ['message' => 'Can we go ahead?'])->assertOk()->json();
    expect($state['status'])->toBe('completed')->and($state['final']['answer'])->toContain('inconsistent')
        ->and($state['final']['requiresClinicianReview'])->toBeTrue();
    Http::assertNothingSent();

    // A protocol that contradicts the exam is an inconsistency too.
    $ct = rcExamCase('CT-AP-IV');
    ImagingCase::where('id', $ct->id)->update(['protocol_id' => Protocol::where('institution_id', $ct->institution_id)->where('code', 'CT-HEAD-NC')->value('id')]);
    expect(implode(' ', AgentTools::contextIssues($ct->refresh())))->toContain('protocol does not match');
});

it('strips rule ids and rule-set identifiers from the conversation, whatever the model writes (live eval finding)', function () {
    [$clean] = AgentRunner::sanitizeAnswer('Status is CLINICIAN_REVIEW_REQUIRED under ct-iodinated v1. - **Prior reaction (allergy.prior_reaction):** hives [renal.dialysis]. Rule set mri-safety@v1 applies.');
    expect($clean)->not->toContain('allergy.prior_reaction')->not->toContain('renal.dialysis')->not->toContain('ct-iodinated')->not->toContain('mri-safety')
        ->toContain('Prior reaction')->toContain('DRAFT rule set');
});
