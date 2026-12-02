<?php

use App\Domain\AfterSign\AfterSignService;
use App\Domain\AfterSign\RecommendationExtractor;
use App\Domain\Agent\BudgetGuard;
use App\Domain\Cases\CasePresenter;
use App\Domain\Cases\FactService;
use App\Domain\Cases\FactSource;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\PolicyVersioning;
use App\Models\User;

beforeEach(fn () => seedDemo());

it('R02: never lets a legacy (pre-isolation) sandbox identity be entered or listed publicly', function () {
    $legacy = new User(['name' => 'Old Sandbox Nurse', 'email' => 'sandbox-nurse-abc@demo-sp.demo.invalid', 'password' => 'x']);
    $legacy->forceFill(['role' => 'nurse', 'institution_id' => demoUser('demo-sp', 'nurse')->institution_id, 'is_demo' => true, 'sandbox_key' => null])->save();
    $this->post(route('demo.enter', $legacy))->assertNotFound();
    $this->assertGuest();
    $this->get('/')->assertInertia(fn ($p) => $p->where('institutions', fn ($list) => collect($list)->flatMap(fn ($i) => collect($i['users'])->pluck('id'))->doesntContain($legacy->id)));
    $this->post(route('demo.enter', demoUser('demo-sp', 'nurse')))->assertRedirect(); // authorized seed still works
});

it('R05: a reservation authorizes exactly one send; a retried step never sends twice', function () {
    config(['radcentria.ai.api_key' => 'k']);
    $g = app(BudgetGuard::class);
    expect($g->reserve('run1:step0', 'marie', null, null))->toBeTrue()
        ->and($g->reserve('run1:step0', 'marie', null, null))->toBeTrue(); // still reserved, not yet sent
    $g->markSent('run1:step0');
    expect($g->reserve('run1:step0', 'marie', null, null))->toBeFalse();
    $g->markFailed('run1:step0');
    expect($g->reserve('run1:step0', 'marie', null, null))->toBeFalse();
});

it('R08: ignores past studies, flags conditional advice, dedupes, and needs a human to confirm "no follow-up"', function () {
    $x = app(RecommendationExtractor::class);
    $items = $x->rules('Prior CT in 2019 recommended follow-up, which was performed. If symptoms persist, consider MRI. Follow-up renal ultrasound in 3 months is recommended. Follow-up renal ultrasound in 3 months is recommended.');
    expect(collect($items)->pluck('excerpt')->all())->toBe(['If symptoms persist, consider MRI.', 'Follow-up renal ultrasound in 3 months is recommended.'])
        ->and($items[0]['ai_status'])->toBe('needs_clarification');

    $case = scenarioCase('demo-sp', 'aftersign_example');
    $rad = demoUser('demo-sp', 'radiologist');
    app(AfterSignService::class)->amend($case, $rad, 'IMPRESSION: No acute abnormality (synthetic).', 'Synthetic correction');
    $stage = fn () => collect(app(CasePresenter::class)->careTimeline($case->refresh())['stages'])->firstWhere('key', 'followup')['status'];
    expect($stage())->not->toBe('not_applicable'); // extraction found nothing, but no human confirmed yet
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('followups.none', $case), reportSeen($case))->assertForbidden();
    $this->actingAs($rad)->post(route('followups.none', $case), reportSeen($case))->assertSessionHas('success');
    expect($stage())->toBe('not_applicable');
});

it('R04: when consent is required, acquisition needs a current documented "given" decision', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $inst = $case->institution;
    $inst->settings = array_merge($inst->settings ?? [], ['consent_required' => true]);
    $inst->save();
    app(PolicyVersioning::class)->applyToCase($case, null);
    $g = app(ClinicalGuard::class);
    expect($g->consentBlocker($case->refresh()))->toContain('no documented consent');
    $nurse = demoUser('demo-sp', 'nurse');
    app(FactService::class)->record($case, $nurse, FactSource::StaffConfirmed, [['key' => 'consent_status', 'value' => 'refused']], null);
    expect($g->consentBlocker($case->refresh()))->toContain('refused');
    app(FactService::class)->record($case->refresh(), $nurse, FactSource::StaffConfirmed, [['key' => 'consent_status', 'value' => 'given']], null);
    expect($g->consentBlocker($case->refresh()))->toBeNull();
    app(FactService::class)->record($case->refresh(), $nurse, FactSource::StaffConfirmed, [['key' => 'consent_status', 'value' => 'withdrawn']], null);
    expect(collect($g->progressionBlockers($case->refresh()))->implode(' '))->toContain('withdrawn');
});
