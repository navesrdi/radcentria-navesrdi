<?php

use App\Domain\AfterSign\RecommendationExtractor;
use App\Domain\AfterSign\SyntheticReports;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\ReportVersion;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    seedDemo();
    config(['radcentria.ai.api_key' => null]); // offline by default; live paths use Http::fake
});

function asCase(): ImagingCase
{
    return scenarioCase('demo-sp', 'aftersign_example');
}

function item(ImagingCase $case, string $kind = 'follow_up_imaging'): FollowupItem
{
    return FollowupItem::where('imaging_case_id', $case->id)->where('kind', $kind)->where('status', '!=', 'SUPERSEDED')->latest('id')->firstOrFail();
}

function approveItem(FollowupItem $i, array $over = [])
{
    return test()->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('followups.transition', [$i, 'approve']), $over + reportSeen($i->imagingCase) + [
        'recipient' => 'both', 'recommendation' => 'Please arrange renal ultrasound in 3 months (synthetic).',
        'patient_message' => 'Your report recommends a follow-up kidney ultrasound in about 3 months. Your doctor will arrange it.',
        'responsible_role' => 'Referring physician', 'due_date' => now()->addMonths(3)->toDateString(),
    ]);
}

it('seeds a completed case with a signed synthetic report and draft items that quote it, with the stated interval only', function () {
    $case = asCase();
    expect($case->state->value)->toBe('COMPLETE');
    $report = ReportVersion::where('imaging_case_id', $case->id)->sole();
    expect($report->status)->toBe('final');
    $items = FollowupItem::where('imaging_case_id', $case->id)->get();
    expect($items)->toHaveCount(2)->and($items->pluck('status')->unique()->all())->toBe(['AWAITING_REVIEW']);
    foreach ($items as $i) {
        expect(str_contains($report->body, $i->excerpt))->toBeTrue();
    }
    expect(item($case)->due_interval)->toBe('in 3 months')->and(item($case, 'clinical_evaluation')->due_interval)->toBeNull();
});

it('versions reports append-only: preliminary → final; a signed report changes only by amendment', function () {
    $case = scenarioCase('demo-us', 'aftersign_example');
    $rad = demoUser('demo-us', 'radiologist');
    $r1 = ReportVersion::where('imaging_case_id', $case->id)->sole();

    $this->actingAs($rad)->post(route('reports.save', $case), ['body' => 'New text', 'status' => 'final'] + reportSeen($case))->assertSessionHas('error', fn ($e) => str_contains($e, 'Amend'));
    expect(fn () => $r1->update(['body' => 'tampered']))->toThrow(LogicException::class);

    $this->actingAs($rad)->post(route('reports.amend', $case), ['body' => SyntheticReports::CT_AP_AMENDMENT, 'reason' => 'Delayed images reviewed'] + reportSeen($case))->assertSessionMissing('error');
    $versions = ReportVersion::where('imaging_case_id', $case->id)->orderBy('version')->get();
    expect($versions->pluck('status')->all())->toBe(['final', 'amended'])
        ->and($versions[0]->body)->toBe(SyntheticReports::CT_AP_FOLLOWUP)
        ->and($versions[1]->supersedes_id)->toBe($versions[0]->id)->and($versions[1]->author_id)->toBe($rad->id);
});

it('runs the full closed loop: approve → communicate → physician + patient acknowledgment → follow-up pending → resolved', function () {
    $case = asCase();
    $i = item($case);
    $rad = demoUser('demo-sp', 'radiologist');

    // Nothing is visible to the patient before a clinician approves and sends it.
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('followups.transition', [$i, 'communicate']), reportSeen($case))->assertSessionHas('error');
    approveItem($i)->assertSessionMissing('error');
    expect($i->refresh()->status)->toBe('APPROVED')->and($i->approved_by)->toBe($rad->id);
    $this->actingAs($rad)->post(route('followups.transition', [$i, 'communicate']), reportSeen($case))->assertSessionMissing('error');
    expect($i->refresh()->status)->toBe('COMMUNICATED');

    // Acknowledgment requires every included recipient; it is a distinct event from sending.
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('followups.transition', [$i, 'acknowledge-physician']))->assertSessionMissing('error');
    expect($i->refresh()->status)->toBe('COMMUNICATED')->and($i->physician_ack_at)->not->toBeNull();

    // The case patient (no portal account in the seed) — give them one to acknowledge.
    $patientUser = demoUser('demo-sp', 'patient');
    $case->patient->update(['user_id' => $patientUser->id]);
    $this->actingAs($patientUser)->get(route('patient.case', $case))->assertInertia(fn ($p) => $p->where('aftersign.nextSteps.0.message', fn ($m) => str_contains($m, 'kidney ultrasound'))->where('aftersign.report', null));
    $this->actingAs($patientUser)->post(route('followups.transition', [$i, 'acknowledge-patient']))->assertSessionMissing('error');
    expect($i->refresh()->status)->toBe('FOLLOW_UP_PENDING'); // due date set

    $this->actingAs(demoUser('demo-sp', 'technologist'))->post(route('followups.transition', [$i, 'resolve']), ['resolution' => 'x'])->assertForbidden();
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('followups.transition', [$i, 'resolve']), ['resolution' => 'Ultrasound scheduled (synthetic).'])->assertSessionMissing('error');
    expect($i->refresh()->status)->toBe('RESOLVED');
});

it('keeps AI drafts as drafts and enforces roles: only radiologists approve or send; patients only acknowledge their own', function () {
    $case = asCase();
    $i = item($case);
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('followups.transition', [$i, 'approve']), ['recipient' => 'patient', 'recommendation' => 'x', 'responsible_role' => 'x'] + reportSeen($case))->assertForbidden();
    $this->actingAs(demoUser('demo-sp', 'technologist'))->post(route('reports.release', $case), reportSeen($case))->assertForbidden();
    $this->actingAs(demoUser('demo-us', 'radiologist'))->post(route('followups.transition', [$i, 'approve']), ['recipient' => 'patient', 'recommendation' => 'x', 'responsible_role' => 'x'] + reportSeen($case))->assertForbidden();
    $this->actingAs(demoUser('demo-sp', 'patient'))->post(route('followups.transition', [$i, 'acknowledge-patient']))->assertForbidden(); // not their case
    approveItem($i, ['responsible_role' => ''])->assertSessionHasErrors('responsible_role');
    expect($i->refresh()->status)->toBe('AWAITING_REVIEW');
});

it('supersedes unsent items and flags communicated ones when the report is amended; stale items cannot be sent', function () {
    $case = asCase();
    $sent = item($case);
    $unsent = item($case, 'clinical_evaluation');
    $rad = demoUser('demo-sp', 'radiologist');
    approveItem($sent);
    $this->actingAs($rad)->post(route('followups.transition', [$sent, 'communicate']), reportSeen($case));
    approveItem($unsent, ['recipient' => 'referring_physician', 'patient_message' => null]);

    $seenV1 = reportSeen($case);
    $this->actingAs($rad)->post(route('reports.amend', $case), ['body' => SyntheticReports::CT_AP_AMENDMENT, 'reason' => 'Lesion is a simple cyst'] + $seenV1)->assertSessionMissing('error');

    expect($unsent->refresh()->status)->toBe('SUPERSEDED');
    $this->actingAs($rad)->post(route('followups.transition', [$unsent, 'communicate']), $seenV1)->assertSessionHas('error');
    // The communicated item is not silently rewritten: same text, flagged for review.
    expect($sent->refresh()->status)->toBe('COMMUNICATED')->and($sent->amendment_flag)->toBeTrue()
        ->and($sent->recommendation)->toContain('renal ultrasound');
    // New drafts come from the amended version; the "no follow-up" sentence is not turned into a recommendation.
    $new = FollowupItem::where('imaging_case_id', $case->id)->where('status', 'AWAITING_REVIEW')->get();
    expect($new->pluck('excerpt')->implode(' '))->not->toContain('No imaging follow-up');
    $props = $this->actingAs($rad)->get(route('cases.show', $case))->viewData('page')['props'];
    expect($props['aftersign']['diff']['added'])->not->toBe([]);
});

it('falls back to deterministic rules when the AI fails, and keeps the manual pathway (failed AI extraction)', function () {
    config(['radcentria.ai.api_key' => 'test-key']);
    Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'x']], 529)]);
    $case = asCase();
    $rad = demoUser('demo-sp', 'radiologist');
    $this->actingAs($rad)->post(route('reports.extract', $case))->assertSessionHas('success', fn ($m) => str_contains($m, 'deterministic rules'));
    expect(FollowupItem::where('imaging_case_id', $case->id)->where('status', 'AWAITING_REVIEW')->pluck('origin')->unique()->all())->toBe(['offline_rules']);

    $this->actingAs($rad)->post(route('followups.create', $case), ['kind' => 'clinical_evaluation', 'excerpt' => 'Not in the report at all', 'recommendation' => 'x', 'recipient' => 'referring_physician'] + reportSeen($case))->assertSessionHas('error');
    $this->actingAs($rad)->post(route('followups.create', $case), ['kind' => 'clinical_evaluation', 'excerpt' => '', 'recommendation' => 'Discuss with urology (synthetic).', 'recipient' => 'referring_physician'] + reportSeen($case))->assertSessionMissing('error');
    expect(FollowupItem::where('imaging_case_id', $case->id)->where('origin', 'manual')->exists())->toBeTrue();
});

it('validates AI output: drops non-verbatim excerpts and intervals the excerpt does not state', function () {
    $body = SyntheticReports::CT_AP_FOLLOWUP;
    $items = app(RecommendationExtractor::class)->validate([
        ['kind' => 'follow_up_imaging', 'excerpt' => 'Follow-up renal ultrasound in 3 months is recommended to characterize the right renal lesion.', 'interval' => 'in 3 months', 'explicit' => true],
        ['kind' => 'clinical_evaluation', 'excerpt' => 'Clinical correlation with prior imaging, if available, is suggested.', 'interval' => 'in 6 weeks', 'explicit' => true], // invented interval
        ['kind' => 'follow_up_imaging', 'excerpt' => 'Biopsy is recommended urgently.', 'interval' => null, 'explicit' => true], // not in report
        ['kind' => 'actionable_finding', 'excerpt' => 'A 9 mm indeterminate hypoattenuating nodule is seen in the right kidney lower pole, too small to characterize.', 'interval' => null, 'explicit' => false],
    ], $body);
    expect($items)->toHaveCount(3)
        ->and($items[0]['due_interval'])->toBe('3 months') // display form; the quote still states "in 3 months"
        ->and($items[1]['due_interval'])->toBeNull()
        ->and($items[2]['ai_status'])->toBe('needs_clarification');
});

it('uses a live AI extraction when available, still validated against the report', function () {
    config(['radcentria.ai.api_key' => 'test-key']);
    Http::fake(['api.anthropic.com/*' => Http::response(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'tool_use', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
        'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'report_recommendations', 'input' => ['items' => [
            ['kind' => 'follow_up_imaging', 'excerpt' => 'Follow-up renal ultrasound in 3 months is recommended to characterize the right renal lesion.', 'interval' => 'in 3 months', 'explicit' => true],
            ['kind' => 'follow_up_imaging', 'excerpt' => 'PET-CT is recommended.', 'interval' => null, 'explicit' => true],
        ]]]]])]);
    $case = asCase();
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('reports.extract', $case))->assertSessionMissing('error');
    $drafts = FollowupItem::where('imaging_case_id', $case->id)->where('status', 'AWAITING_REVIEW')->get();
    expect($drafts)->toHaveCount(1)->and($drafts[0]->origin)->toBe('ai');
});

it('releases the report text to the patient only after a clinician releases it', function () {
    $case = asCase();
    $patientUser = demoUser('demo-sp', 'patient');
    $case->patient->update(['user_id' => $patientUser->id]);
    $this->actingAs($patientUser)->get(route('patient.case', $case))->assertInertia(fn ($p) => $p->where('aftersign.reportStatus', 'signed_not_released')->where('aftersign.report', null)->where('aftersign.nextSteps', []));
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->post(route('reports.release', $case), reportSeen($case))->assertSessionMissing('error');
    $this->actingAs($patientUser)->get(route('patient.case', $case))->assertInertia(fn ($p) => $p->where('aftersign.reportStatus', 'available')->where('aftersign.report.version', 1));
});

it('isolates AfterSign across sandboxes and institutions (dashboard and actions)', function () {
    $sp = Institution::where('slug', 'demo-sp')->first();
    $this->post(route('demo.sandbox'), ['institution_id' => $sp->id]);
    $sandboxRad = User::where('sandbox_key', session('sandbox_key'))->where('role', 'radiologist')->firstOrFail();
    $case = asCase();

    $props = $this->actingAs($sandboxRad)->get(route('aftersign'))->viewData('page')['props'];
    expect($props['awaitingApproval'])->toBe([]);
    approveItem(item($case)); // by the fixed radiologist: fine
    $this->actingAs($sandboxRad)->post(route('followups.transition', [item($case), 'communicate']), reportSeen($case))->assertForbidden();

    $fixed = $this->actingAs(demoUser('demo-sp', 'radiologist'))->get(route('aftersign'))->viewData('page')['props'];
    expect(collect($fixed['readyToSend'])->pluck('caseId')->all())->toBe([$case->id]);
    $us = $this->actingAs(demoUser('demo-us', 'radiologist'))->get(route('aftersign'))->viewData('page')['props'];
    expect(collect($us['readyToSend'])->pluck('caseId')->all())->toBe([]);
    $this->actingAs(demoUser('demo-sp', 'technologist'))->get(route('aftersign'))->assertForbidden();
});

it('is fully hidden behind the feature flag', function () {
    config(['radcentria.aftersign.enabled' => false]);
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->get(route('aftersign'))->assertNotFound();
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->get(route('cases.show', asCase()))->assertInertia(fn ($p) => $p->where('aftersign', null));
});
