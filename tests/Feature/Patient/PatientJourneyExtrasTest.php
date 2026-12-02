<?php

use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\PatientQuestion;
use App\Models\User;

beforeEach(fn () => seedDemo());

function sandboxPatientCase($test, string $slug = 'demo-sp'): ImagingCase
{
    $test->post(route('demo.sandbox'), ['institution_id' => Institution::where('slug', $slug)->value('id')]);

    return ImagingCase::where('is_sandbox', true)->latest('id')->firstOrFail();
}

it('lets the patient ask a named member of the care team, staff answer with their name, and the patient mark it clarified', function () {
    $case = sandboxPatientCase($this);
    $patient = auth()->user();
    $this->post(route('patient.questions.store', $case), ['audience' => 'technologist', 'body' => 'How long will the scan take?'])->assertSessionHas('success');
    $this->post(route('patient.questions.store', $case), ['audience' => 'technologist', 'body' => 'How long will the scan take?']); // duplicate ignored
    expect(PatientQuestion::where('imaging_case_id', $case->id)->count())->toBe(1);
    $q = PatientQuestion::first();

    // Other patients and the shared demo team cannot answer or read it.
    $this->actingAs(demoUser('demo-sp', 'technologist'))->post(route('questions.answer', [$case, $q]), ['answer' => 'x'])->assertForbidden();
    $tech = User::where('sandbox_key', $case->sandbox_key)->where('role', 'technologist')->first();
    $this->actingAs($tech)->get(route('cases.show', $case))->assertInertia(fn ($p) => $p->where('patientQuestions.0.body', 'How long will the scan take?'));
    $this->actingAs($tech)->post(route('questions.answer', [$case, $q]), ['answer' => 'Usually about 15 minutes on the table (synthetic).'])->assertSessionHas('success');
    $this->actingAs($tech)->post(route('questions.answer', [$case, $q]), ['answer' => 'again'])->assertSessionHas('error');

    $this->actingAs($patient)->get(route('patient.case', $case))->assertInertia(fn ($p) => $p
        ->where('myQuestions.0.status', 'answered')->where('myQuestions.0.answeredBy', $tech->name));
    $this->post(route('patient.questions.clarified', [$case, $q]))->assertSessionHas('success');
    expect($q->refresh()->status)->toBe('clarified');
    $this->actingAs(demoUser('demo-sp', 'patient'))->post(route('patient.questions.store', $case), ['audience' => 'nurse', 'body' => 'x'])->assertForbidden();
});

it('offers a calendar file without clinical details, in UTC, with a reminder', function () {
    $case = sandboxPatientCase($this);
    $r = $this->get(route('patient.calendar', $case))->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
    $ics = $r->getContent();
    expect($ics)->toContain('BEGIN:VCALENDAR')->toContain('SUMMARY:Imaging appointment')->toContain('TRIGGER:-P1D')
        ->toContain('DTSTART:'.$case->scheduled_at->copy()->utc()->format('Ymd\THis\Z'))
        ->not->toContain('contrast')->not->toContain('CT abdomen');
    $this->actingAs(demoUser('demo-sp', 'patient'))->get(route('patient.calendar', $case))->assertForbidden();
});

it('shows synthetic facility guidance without a map link, and the journey starts at "Exam requested"', function () {
    $case = sandboxPatientCase($this);
    $this->get(route('patient.case', $case))->assertInertia(fn ($p) => $p
        ->where('facility.synthetic', true)->where('facility.mapUrl', null)
        ->where('care.stages.0.key', 'order')->where('care.stages.0.status', 'done'));
});
