<?php

use App\Domain\AfterSign\AfterSignService;
use App\Domain\AfterSign\SyntheticReports;
use App\Models\AuditEvent;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\ReportVersion;

/*
 * P0 (independent audit): tab A opened report v1, tab B saved v2, tab A pressed "release" and the system released
 * v2, which A never saw. Every publication-type action now carries the version the professional saw (id AND number)
 * and is validated in the same transaction that writes it. Stale → recoverable 409; identical repeat → no-op.
 */

beforeEach(function () {
    seedDemo();
    config(['radcentria.ai.api_key' => null]); // deterministic extraction, no network
});

const PV_STALE = 'This case was updated by another professional. Review the latest information before continuing.';

function pvCase(): ImagingCase
{
    return scenarioCase('demo-sp', 'aftersign_example');
}

function pvRad()
{
    return demoUser('demo-sp', 'radiologist');
}

function pvAudits(ImagingCase $case, string $type): int
{
    return AuditEvent::where('imaging_case_id', $case->id)->where('event_type', $type)->count();
}

/** A reportable case with no report yet (both tabs start from "no report"). */
function pvEmptyCase(): ImagingCase
{
    $case = scenarioCase('demo-sp', 'routine');
    ImagingCase::whereKey($case->id)->update(['state' => 'COMPLETE']);
    expect(ReportVersion::where('imaging_case_id', $case->id)->exists())->toBeFalse();

    return $case->refresh();
}

it('release: a stale tab never publishes a version it did not see (two tabs)', function () {
    $case = pvCase();
    $rad = pvRad();
    $tabA = reportSeen($case); // tab A shows v1
    // Tab B amends: v2.
    $this->actingAs($rad)->post(route('reports.amend', $case), ['body' => SyntheticReports::CT_AP_AMENDMENT, 'reason' => 'Delayed images reviewed'] + reportSeen($case))
        ->assertSessionMissing('error');
    expect(app(AfterSignService::class)->latest($case)->version)->toBe(2);

    // Tab A presses release with v1: refused, recoverable, nothing released.
    $this->actingAs($rad)->post(route('reports.release', $case), $tabA)->assertSessionHas('error', PV_STALE);
    $this->actingAs($rad)->postJson(route('reports.release', $case), $tabA)->assertStatus(409)->assertJson(['message' => PV_STALE]);
    expect(ReportVersion::where('imaging_case_id', $case->id)->whereNotNull('released_at')->exists())->toBeFalse()
        ->and(pvAudits($case, 'report.released'))->toBe(0);

    // After reloading (v2 on screen) the release goes through, for exactly v2.
    $this->actingAs($rad)->post(route('reports.release', $case), reportSeen($case))->assertSessionHas('success');
    expect(ReportVersion::where('imaging_case_id', $case->id)->whereNotNull('released_at')->pluck('version')->all())->toBe([2]);
});

it('release: the version id and number must both match the latest version; both are required', function () {
    $case = pvCase();
    $rad = pvRad();
    $v1 = reportSeen($case);
    $this->actingAs($rad)->post(route('reports.release', $case))->assertSessionHasErrors(['report_version_id', 'report_version']);
    $this->actingAs($rad)->post(route('reports.release', $case), ['report_version_id' => $v1['report_version_id'], 'report_version' => 2])->assertSessionHas('error', PV_STALE);
    $this->actingAs($rad)->post(route('reports.release', $case), ['report_version_id' => $v1['report_version_id'] + 999, 'report_version' => 1])->assertSessionHas('error', PV_STALE);
    expect(ReportVersion::where('imaging_case_id', $case->id)->whereNotNull('released_at')->exists())->toBeFalse();
});

it('release is idempotent: a repeated identical request neither re-stamps nor re-audits', function () {
    $case = pvCase();
    $rad = pvRad();
    $seen = reportSeen($case);
    $this->actingAs($rad)->post(route('reports.release', $case), $seen)->assertSessionHas('success');
    $first = ReportVersion::find($seen['report_version_id'])->released_at;
    $this->travel(5)->minutes();
    $this->actingAs($rad)->post(route('reports.release', $case), $seen)->assertSessionHas('success');
    expect(ReportVersion::find($seen['report_version_id'])->released_at->equalTo($first))->toBeTrue()
        ->and(pvAudits($case, 'report.released'))->toBe(1);
});

it('confirm-none: a stale tab cannot confirm "no follow-up" for a report that changed meanwhile', function () {
    $case = pvCase();
    $rad = pvRad();
    $svc = app(AfterSignService::class);
    $svc->amend($case, $rad, 'IMPRESSION: No acute abnormality (synthetic).', 'Synthetic correction');
    $tabA = reportSeen($case); // v2, no open items
    // Tab B amends again (v3) — tab A has not seen it.
    $svc->amend($case, $rad, 'IMPRESSION: Normal study (synthetic). No follow-up is required.', 'Second synthetic correction', ...array_values($tabA));
    expect(FollowupItem::where('imaging_case_id', $case->id)->whereIn('status', ['AWAITING_REVIEW', 'APPROVED'])->exists())->toBeFalse();

    $this->actingAs($rad)->post(route('followups.none', $case), $tabA)->assertSessionHas('error', PV_STALE);
    $this->actingAs($rad)->postJson(route('followups.none', $case), $tabA)->assertStatus(409);
    expect(pvAudits($case, 'aftersign.no_followup_confirmed'))->toBe(0);

    $this->actingAs($rad)->post(route('followups.none', $case), reportSeen($case))->assertSessionHas('success', fn ($m) => str_contains($m, 'v3'));
    expect(pvAudits($case, 'aftersign.no_followup_confirmed'))->toBe(1);
    // Idempotent: the same confirmation again records nothing new.
    $this->actingAs($rad)->post(route('followups.none', $case), reportSeen($case))->assertSessionHas('success');
    expect(pvAudits($case, 'aftersign.no_followup_confirmed'))->toBe(1);
});

it('confirm-none: refused while items drafted from the seen version are open; requires the version fields', function () {
    $case = pvCase();
    $rad = pvRad();
    $this->actingAs($rad)->post(route('followups.none', $case))->assertSessionHasErrors(['report_version_id', 'report_version']);
    $this->actingAs($rad)->post(route('followups.none', $case), reportSeen($case))->assertSessionHas('error', fn ($e) => str_contains($e, 'Open follow-up items'));
    expect(pvAudits($case, 'aftersign.no_followup_confirmed'))->toBe(0);
});

it('sign: a final signature from a stale tab never signs over a newer draft (concurrent versions)', function () {
    $case = pvEmptyCase();
    $rad = pvRad();
    $none = ['report_version_id' => null, 'report_version' => null];
    // Tab B saves a preliminary v1 while tab A still shows "no report".
    $this->actingAs($rad)->post(route('reports.save', $case), ['body' => 'Preliminary text from tab B (synthetic).', 'status' => 'preliminary'] + $none)->assertSessionHas('success');
    $this->actingAs($rad)->post(route('reports.save', $case), ['body' => 'Final text from tab A (synthetic).', 'status' => 'final'] + $none)->assertSessionHas('error', PV_STALE);
    expect(ReportVersion::where('imaging_case_id', $case->id)->pluck('status')->all())->toBe(['preliminary']);

    // Tab A reloads (v1 on screen) and signs: v2 final. A double click / retry does not create v3 nor re-extract.
    $sign = ['body' => SyntheticReports::CT_AP_FOLLOWUP, 'status' => 'final'] + reportSeen($case);
    $this->actingAs($rad)->post(route('reports.save', $case), $sign)->assertSessionHas('success');
    $this->actingAs($rad)->post(route('reports.save', $case), $sign)->assertSessionHas('success');
    expect(ReportVersion::where('imaging_case_id', $case->id)->orderBy('version')->pluck('status')->all())->toBe(['preliminary', 'final'])
        ->and(pvAudits($case, 'report.final'))->toBe(1)
        ->and(pvAudits($case, 'aftersign.extracted'))->toBe(1);
});

it('amend: two tabs amending the same signed version — the second is refused; an identical repeat is a no-op', function () {
    $case = pvCase();
    $rad = pvRad();
    $v1 = reportSeen($case);
    $amendA = ['body' => SyntheticReports::CT_AP_AMENDMENT, 'reason' => 'Delayed images reviewed (tab A)'] + $v1;
    $this->actingAs($rad)->post(route('reports.amend', $case), $amendA)->assertSessionHas('success');
    $this->actingAs($rad)->post(route('reports.amend', $case), $amendA)->assertSessionHas('success'); // double click
    $this->actingAs($rad)->post(route('reports.amend', $case), ['body' => 'Different correction (tab B, synthetic).', 'reason' => 'Tab B'] + $v1)
        ->assertSessionHas('error', PV_STALE);
    expect(ReportVersion::where('imaging_case_id', $case->id)->orderBy('version')->pluck('status')->all())->toBe(['final', 'amended'])
        ->and(pvAudits($case, 'report.amended'))->toBe(1)
        ->and(ReportVersion::where('imaging_case_id', $case->id)->where('version', 2)->value('amendment_reason'))->toBe('Delayed images reviewed (tab A)');
});

it('approve and send are bound to the version the item was shown with; stale → 409; repeats are no-ops', function () {
    $case = pvCase();
    $rad = pvRad();
    $item = FollowupItem::where('imaging_case_id', $case->id)->where('kind', 'follow_up_imaging')->firstOrFail();
    $approve = ['recipient' => 'referring_physician', 'recommendation' => 'Please arrange renal ultrasound in 3 months (synthetic).', 'responsible_role' => 'Referring physician'];
    $seen = reportSeen($case);

    $this->actingAs($rad)->post(route('followups.transition', [$item, 'approve']), $approve)->assertSessionHasErrors('report_version_id');
    $this->actingAs($rad)->post(route('followups.transition', [$item, 'approve']), $approve + ['report_version_id' => $seen['report_version_id'], 'report_version' => 7])->assertSessionHas('error', PV_STALE);
    $this->actingAs($rad)->post(route('followups.transition', [$item, 'approve']), $approve + $seen)->assertSessionHas('success');
    $this->actingAs($rad)->post(route('followups.transition', [$item, 'approve']), $approve + $seen)->assertSessionHas('success'); // retry
    expect($item->refresh()->status)->toBe('APPROVED')->and(pvAudits($case, 'aftersign.approved'))->toBe(1);

    $this->actingAs($rad)->post(route('followups.transition', [$item, 'communicate']), $seen)->assertSessionHas('success');
    $this->actingAs($rad)->post(route('followups.transition', [$item, 'communicate']), $seen)->assertSessionHas('success'); // retry
    expect($item->refresh()->status)->toBe('COMMUNICATED')->and(pvAudits($case, 'aftersign.communicated'))->toBe(1);

    // A second, still-approved item in a tab opened before an amendment cannot be sent with the old version.
    $other = FollowupItem::where('imaging_case_id', $case->id)->where('kind', 'clinical_evaluation')->firstOrFail();
    $this->actingAs($rad)->post(route('followups.transition', [$other, 'approve']), $approve + $seen)->assertSessionHas('success');
    app(AfterSignService::class)->amend($case, $rad, SyntheticReports::CT_AP_AMENDMENT, 'Synthetic correction', ...array_values($seen));
    $this->actingAs($rad)->postJson(route('followups.transition', [$other, 'communicate']), $seen)->assertStatus(409);
    expect($other->refresh()->status)->toBe('SUPERSEDED')->and($other->communicated_at)->toBeNull();
});
