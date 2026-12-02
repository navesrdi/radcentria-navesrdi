<?php

use App\Domain\AfterSign\AfterSignPresenter;
use App\Domain\AfterSign\AfterSignService;
use App\Domain\AfterSign\SyntheticReports;
use App\Models\AuditEvent;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\ReportVersion;
use Illuminate\Support\Carbon;

/*
 * Independent audit: every follow-up item (manual drafts included) belongs to ONE signed report version, by identity;
 * a new version (addendum/amendment) never inherits approval, dismissal, acknowledgments or follow-up state from the
 * items of the previous one — not even when it is signed in the same second. Old items keep their history.
 */

beforeEach(function () {
    seedDemo();
    config(['radcentria.ai.api_key' => null]); // deterministic extraction, no network
});

afterEach(fn () => Carbon::setTestNow());

const VB_STALE = 'This case was updated by another professional. Review the latest information before continuing.';
const VB_NO_FOLLOWUP = 'IMPRESSION: Normal study (synthetic). No follow-up is required.';

function vbCase(): ImagingCase
{
    return scenarioCase('demo-sp', 'aftersign_example');
}

function vbRad()
{
    return demoUser('demo-sp', 'radiologist');
}

function vbManual(array $over = []): array
{
    return $over + ['kind' => 'clinical_evaluation', 'excerpt' => '', 'recommendation' => 'Discuss with urology (synthetic).', 'recipient' => 'referring_physician'];
}

/** Approve + send + acknowledge (physician and patient) one v1 item: a follow-up obligation in progress. */
function vbRunLoop(ImagingCase $case, FollowupItem $item): FollowupItem
{
    $rad = vbRad();
    $seen = reportSeen($case);
    test()->actingAs($rad)->post(route('followups.transition', [$item, 'approve']), $seen + [
        'recipient' => 'both', 'recommendation' => 'Please arrange renal ultrasound in 3 months (synthetic).',
        'patient_message' => 'Your report recommends a follow-up kidney ultrasound in about 3 months (synthetic).',
        'responsible_role' => 'Referring physician', 'due_date' => now()->addMonths(3)->toDateString(),
    ])->assertSessionHas('success');
    test()->actingAs($rad)->post(route('followups.transition', [$item, 'communicate']), $seen)->assertSessionHas('success');
    test()->actingAs(demoUser('demo-sp', 'nurse'))->post(route('followups.transition', [$item, 'acknowledge-physician']))->assertSessionHas('success');
    $patient = demoUser('demo-sp', 'patient');
    $case->patient->update(['user_id' => $patient->id]);
    test()->actingAs($patient)->post(route('followups.transition', [$item, 'acknowledge-patient']))->assertSessionHas('success');

    return $item->refresh();
}

it('binds a manual draft to the signed version the clinician saw; requires it; refuses a stale one; a repeat is a no-op', function () {
    $case = vbCase();
    $rad = vbRad();
    $v1 = reportSeen($case);

    // The seen version is required (both fields).
    $this->actingAs($rad)->post(route('followups.create', $case), vbManual())->assertSessionHasErrors(['report_version_id', 'report_version']);

    $this->actingAs($rad)->post(route('followups.create', $case), vbManual() + $v1)->assertSessionHas('success');
    $this->actingAs($rad)->post(route('followups.create', $case), vbManual() + $v1)->assertSessionHas('success'); // double click
    $manual = FollowupItem::where('imaging_case_id', $case->id)->where('origin', 'manual')->get();
    expect($manual)->toHaveCount(1)->and($manual[0]->report_version_id)->toBe($v1['report_version_id']);

    // Another tab amends (v2). The form still showing v1 is refused, recoverably; nothing is attached to v2 silently.
    app(AfterSignService::class)->amend($case, $rad, SyntheticReports::CT_AP_AMENDMENT, 'Synthetic correction', ...array_values($v1));
    $before = FollowupItem::where('imaging_case_id', $case->id)->count();
    $this->actingAs($rad)->post(route('followups.create', $case), vbManual(['recommendation' => 'Late draft (synthetic).']) + $v1)->assertSessionHas('error', VB_STALE);
    $this->actingAs($rad)->postJson(route('followups.create', $case), vbManual(['recommendation' => 'Late draft (synthetic).']) + $v1)->assertStatus(409);
    // A mismatched pair (v2 id with the v1 number) is stale too.
    $v2 = reportSeen($case);
    $this->actingAs($rad)->post(route('followups.create', $case), vbManual() + ['report_version_id' => $v2['report_version_id'], 'report_version' => 1])->assertSessionHas('error', VB_STALE);
    expect(FollowupItem::where('imaging_case_id', $case->id)->count())->toBe($before);

    // After reloading (v2 on screen) the draft is bound to v2 exactly; the v1 manual draft keeps its own version (superseded).
    $this->actingAs($rad)->post(route('followups.create', $case), vbManual(['recommendation' => 'Draft on v2 (synthetic).']) + $v2)->assertSessionHas('success');
    expect(FollowupItem::where('recommendation', 'Draft on v2 (synthetic).')->sole()->report_version_id)->toBe($v2['report_version_id'])
        ->and($manual[0]->refresh()->report_version_id)->toBe($v1['report_version_id'])
        ->and($manual[0]->status)->toBe('SUPERSEDED');
});

it('an amendment signed in the same second inherits nothing from the previous version; old items keep their history', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00'));
    $case = vbCase();
    $rad = vbRad();
    $svc = app(AfterSignService::class);
    $v1 = reportSeen($case);

    $followed = vbRunLoop($case, FollowupItem::where('imaging_case_id', $case->id)->where('kind', 'follow_up_imaging')->firstOrFail());
    expect($followed->status)->toBe('FOLLOW_UP_PENDING');
    $approvedOnly = FollowupItem::where('imaging_case_id', $case->id)->where('kind', 'clinical_evaluation')->firstOrFail();
    $this->actingAs($rad)->post(route('followups.transition', [$approvedOnly, 'approve']), $v1 + [
        'recipient' => 'referring_physician', 'recommendation' => 'Correlate with prior imaging (synthetic).', 'responsible_role' => 'Radiologist',
    ])->assertSessionHas('success');
    $this->actingAs($rad)->post(route('followups.create', $case), vbManual() + $v1)->assertSessionHas('success');
    $rejected = FollowupItem::where('imaging_case_id', $case->id)->where('origin', 'manual')->sole();
    $this->actingAs($rad)->post(route('followups.transition', [$rejected, 'reject']), ['reason' => 'Not actionable (synthetic).'])->assertSessionHas('success');

    // Amendment in the SAME second as every action above (time is frozen).
    $this->actingAs($rad)->post(route('reports.amend', $case), ['body' => SyntheticReports::CT_AP_AMENDMENT, 'reason' => 'Same-second correction'] + $v1)->assertSessionHas('success');
    $v2 = ReportVersion::where('imaging_case_id', $case->id)->where('version', 2)->sole();
    expect($v2->created_at->equalTo(Carbon::now()))->toBeTrue();
    $this->actingAs($rad)->post(route('followups.create', $case), vbManual(['recommendation' => 'New draft on v2 (synthetic).']) + reportSeen($case))->assertSessionHas('success');

    // Old items: history intact. The communicated obligation is NOT lost: still pending, acks kept, flagged for review.
    $followed->refresh();
    expect($followed->report_version_id)->toBe($v1['report_version_id'])
        ->and($followed->status)->toBe('FOLLOW_UP_PENDING')
        ->and($followed->physician_ack_at)->not->toBeNull()->and($followed->patient_ack_at)->not->toBeNull()
        ->and($followed->amendment_flag)->toBeTrue();
    expect($approvedOnly->refresh()->status)->toBe('SUPERSEDED')->and($approvedOnly->approved_at)->not->toBeNull(); // approval kept as history
    expect($rejected->refresh()->status)->toBe('REJECTED')->and($rejected->review_note)->toBe('Not actionable (synthetic).');

    // v2 items start from scratch: no approval, dismissal, acknowledgment, due date or follow-up state inherited.
    $v2Items = FollowupItem::where('report_version_id', $v2->id)->get();
    expect($v2Items)->not->toBeEmpty();
    foreach ($v2Items as $i) {
        expect($i->status)->toBe('AWAITING_REVIEW')
            ->and($i->approved_by)->toBeNull()->and($i->approved_at)->toBeNull()
            ->and($i->communicated_at)->toBeNull()->and($i->physician_ack_at)->toBeNull()->and($i->patient_ack_at)->toBeNull()
            ->and($i->due_date)->toBeNull()->and($i->resolved_at)->toBeNull()->and($i->review_note)->toBeNull()
            ->and($i->amendment_flag)->toBeFalse();
    }

    // Presenter (case page and dashboard): version by identity, never "latest by timestamp".
    $view = app(AfterSignPresenter::class)->forCase($case->refresh(), $rad);
    $byId = collect($view['items'])->keyBy('id');
    expect($byId[$followed->id]['isLatestVersion'])->toBeFalse()->and($byId[$v2Items[0]->id]['isLatestVersion'])->toBeTrue();
    $dash = app(AfterSignPresenter::class)->dashboard($rad);
    expect(collect($dash['followUpPending'])->firstWhere('id', $followed->id)['isLatestVersion'])->toBeFalse()
        ->and(collect($dash['amendmentFlags'])->pluck('id')->all())->toContain($followed->id)
        ->and(collect($dash['awaitingApproval'])->firstWhere('id', $v2Items[0]->id)['isLatestVersion'])->toBeTrue();

    // The current loop: v2 items plus the still-open v1 obligation; closed v1 items do not count.
    expect(AfterSignService::currentLoopStatuses($case)->sort()->values()->all())
        ->toBe(collect($v2Items->pluck('status'))->push('FOLLOW_UP_PENDING')->sort()->values()->all());

    // A v2 item sent to the patient needs the patient's own acknowledgment (the v1 ack does not carry over).
    $v2Item = $v2Items->firstWhere('origin', 'manual');
    $seen = reportSeen($case);
    $this->actingAs($rad)->post(route('followups.transition', [$v2Item, 'approve']), $seen + [
        'recipient' => 'both', 'recommendation' => 'Corrected communication (synthetic).', 'patient_message' => 'Corrected message (synthetic).',
        'responsible_role' => 'Referring physician',
    ])->assertSessionHas('success');
    $this->actingAs($rad)->post(route('followups.transition', [$v2Item, 'communicate']), $seen)->assertSessionHas('success');
    expect($v2Item->refresh()->status)->toBe('COMMUNICATED')->and($v2Item->patient_ack_at)->toBeNull()->and($v2Item->physician_ack_at)->toBeNull();

    // The old obligation can still be closed (its history continues on its own version).
    $this->actingAs(demoUser('demo-sp', 'nurse'))->post(route('followups.transition', [$followed, 'resolve']), ['resolution' => 'Superseded by corrected communication (synthetic).'])->assertSessionHas('success');
    expect($followed->refresh()->status)->toBe('RESOLVED')->and($followed->report_version_id)->toBe($v1['report_version_id']);
});

it('"no follow-up needed" is bound to one version: a same-second amendment starts unconfirmed', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 11:00:00'));
    $case = vbCase();
    $rad = vbRad();
    $svc = app(AfterSignService::class);

    // v1: the radiologist rejects every draft and confirms "no follow-up needed".
    foreach (FollowupItem::where('imaging_case_id', $case->id)->get() as $i) {
        $this->actingAs($rad)->post(route('followups.transition', [$i, 'reject']), ['reason' => 'Not actionable (synthetic).'])->assertSessionHas('success');
    }
    $v1 = reportSeen($case);
    $this->actingAs($rad)->post(route('followups.none', $case), $v1)->assertSessionHas('success');
    expect(AfterSignService::noFollowupConfirmed($case))->toBeTrue()
        ->and(ReportVersion::find($v1['report_version_id'])->no_followup_confirmed_by)->toBe($rad->id);

    // Amendment in the same second, with no recommendation in it.
    $svc->amend($case, $rad, VB_NO_FOLLOWUP, 'Same-second correction', ...array_values($v1));
    $v2 = reportSeen($case);
    expect(FollowupItem::where('report_version_id', $v2['report_version_id'])->exists())->toBeFalse()
        ->and(AfterSignService::noFollowupConfirmed($case))->toBeFalse()
        ->and(ReportVersion::find($v2['report_version_id'])->no_followup_confirmed_at)->toBeNull()
        ->and(ReportVersion::find($v1['report_version_id'])->no_followup_confirmed_at)->not->toBeNull() // history kept
        ->and(app(AfterSignPresenter::class)->forCase($case, $rad)['noFollowupConfirmed'])->toBeFalse()
        // v1's rejected items are history only: they do not describe (or dismiss) the v2 loop.
        ->and(AfterSignService::currentLoopStatuses($case)->all())->toBe([]);

    // A tab still showing v1 cannot confirm for v2; v2 needs its own confirmation, recorded once.
    $this->actingAs($rad)->postJson(route('followups.none', $case), $v1)->assertStatus(409);
    $this->actingAs($rad)->post(route('followups.none', $case), $v2)->assertSessionHas('success', fn ($m) => str_contains($m, 'v2'));
    $this->actingAs($rad)->post(route('followups.none', $case), $v2)->assertSessionHas('success'); // repeat
    expect(AfterSignService::noFollowupConfirmed($case))->toBeTrue()
        ->and(AuditEvent::where('imaging_case_id', $case->id)->where('event_type', 'aftersign.no_followup_confirmed')->count())->toBe(2);
});

it('backfills the per-version confirmation from existing audit events, by version identity', function () {
    $case = vbCase();
    $rad = vbRad();
    foreach (FollowupItem::where('imaging_case_id', $case->id)->get() as $i) {
        app(AfterSignService::class)->reject($i, $rad, 'Not actionable (synthetic).');
    }
    $v1 = reportSeen($case);
    app(AfterSignService::class)->confirmNoFollowup($case, $rad, ...array_values($v1));
    app(AfterSignService::class)->amend($case, $rad, VB_NO_FOLLOWUP, 'Correction', ...array_values($v1));
    ReportVersion::where('imaging_case_id', $case->id)->update(['no_followup_confirmed_at' => null, 'no_followup_confirmed_by' => null]);

    (require database_path('migrations/2026_12_09_000100_report_version_no_followup_confirmation.php'))->up();
    expect(ReportVersion::find($v1['report_version_id'])->no_followup_confirmed_by)->toBe($rad->id)
        ->and(ReportVersion::where('imaging_case_id', $case->id)->where('version', 2)->value('no_followup_confirmed_at'))->toBeNull();
});
