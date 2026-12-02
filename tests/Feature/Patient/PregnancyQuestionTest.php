<?php

use App\Domain\Cases\FactCatalog;
use App\Domain\Cases\FactService;
use App\Models\ImagingCase;
use App\Models\Patient;
use App\Models\User;

/*
 * UX overhaul finding: the pregnancy question was shown or hidden from the administrative sex. It is now asked to
 * every patient (never inferred from sex, gender, name or appearance); "I don't know" stays a valid answer.
 */

beforeEach(fn () => seedDemo());

it('asks the pregnancy question to every patient, whatever the administrative sex, with a reason', function () {
    foreach (['M', 'F', 'O', null] as $sex) {
        $p = new Patient(['sex' => $sex]);
        expect(array_keys(FactCatalog::patientQuestions($p, 'CT', 'iv_iodinated')))->toContain('pregnancy')
            ->and(FactCatalog::requiredKeys($p, 'CT', 'iv_iodinated'))->toContain('pregnancy');
    }
    expect(FactCatalog::get('pregnancy')['why'])->toContain('cannot be assumed from sex or gender');
});

it('shows the question to a male-registered patient and accepts "unknown"', function () {
    $case = ImagingCase::whereHas('patient', fn ($q) => $q->where('sex', 'M'))->where('state', 'DRAFT')->first()
        ?? scenarioCase('demo-sp', 'hero');
    $case->patient->forceFill(['sex' => 'M'])->save();
    $user = User::find($case->patient->user_id);
    $this->actingAs($user)->get(route('patient.case', $case))
        ->assertInertia(fn ($page) => $page->where('questions', fn ($qs) => collect($qs)->contains('key', 'pregnancy')));
    patientAnswers($user, $case, [['key' => 'pregnancy', 'value' => 'unknown']])->assertSessionMissing('error');
    expect(app(FactService::class)->current($case->refresh())['pregnancy']->value)->toBe('unknown');
});
