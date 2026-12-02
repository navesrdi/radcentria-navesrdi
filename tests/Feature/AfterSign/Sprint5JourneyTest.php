<?php

use App\Domain\AfterSign\AfterSignService;
use App\Domain\Cases\CasePresenter;
use App\Domain\Workflow\WorkflowException;
use App\Models\AuditEvent;
use App\Models\FollowupItem;
use App\Models\ReportVersion;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => seedDemo());

function s5Stage(array $care, string $key): array
{
    return collect($care['stages'])->firstWhere('key', $key);
}

it('distinguishes a signed report from a report released to the patient', function () {
    $case = scenarioCase('demo-sp', 'aftersign_example'); // signed, not released
    $p = app(CasePresenter::class);
    expect(s5Stage($p->careTimeline($case, false), 'report')['status'])->toBe('done')
        ->and(s5Stage($p->careTimeline($case, false), 'report')['note'])->toContain('not released')
        ->and(s5Stage($p->careTimeline($case, true), 'report')['status'])->toBe('current')
        ->and(s5Stage($p->careTimeline($case, true), 'report')['note'])->toContain('will share it');
    app(AfterSignService::class)->release($case, demoUser('demo-sp', 'radiologist'), ...array_values(reportSeen($case)));
    expect(s5Stage($p->careTimeline($case->refresh(), true), 'report')['status'])->toBe('done');
});

it('marks follow-up as not applicable when every proposal was rejected, instead of pending forever', function () {
    $case = scenarioCase('demo-sp', 'aftersign_example');
    $rad = demoUser('demo-sp', 'radiologist');
    foreach (FollowupItem::where('imaging_case_id', $case->id)->where('status', 'AWAITING_REVIEW')->get() as $i) {
        app(AfterSignService::class)->reject($i, $rad, 'Not a recommendation for this patient (synthetic review).');
    }
    $st = s5Stage(app(CasePresenter::class)->careTimeline($case->refresh()), 'followup');
    expect($st['status'])->toBe('not_applicable')->and($st['note'])->toContain('rejected');
});

it('marks follow-up as not applicable when the extraction found no explicit recommendation', function () {
    $case = scenarioCase('demo-sp', 'aftersign_example');
    $rad = demoUser('demo-sp', 'radiologist');
    app(AfterSignService::class)->amend($case, $rad, 'FINDINGS: Normal study (synthetic). IMPRESSION: No acute abnormality.', 'Synthetic correction');
    // R08: "no follow-up" is never concluded automatically; the radiologist confirms it explicitly.
    expect(s5Stage(app(CasePresenter::class)->careTimeline($case->refresh()), 'followup')['status'])->not->toBe('not_applicable');
    $this->actingAs($rad)->post(route('followups.none', $case), reportSeen($case))->assertSessionHas('success');
    $st = s5Stage(app(CasePresenter::class)->careTimeline($case->refresh()), 'followup');
    expect(FollowupItem::where('imaging_case_id', $case->id)->whereIn('status', ['AWAITING_REVIEW', 'APPROVED'])->count())->toBe(0)
        ->and($st['status'])->toBe('not_applicable');
});

it('discards an extraction whose report was amended while the AI call was running', function () {
    config(['radcentria.ai.api_key' => 'test-key']);
    $case = scenarioCase('demo-sp', 'aftersign_example');
    $rad = demoUser('demo-sp', 'radiologist');
    $this->actingAs($rad);
    $old = app(AfterSignService::class)->latest($case);
    Http::fake(['api.anthropic.com/*' => function () use ($case, $old, $rad) {
        // Concurrent amendment lands during the model call.
        ReportVersion::create(['imaging_case_id' => $case->id, 'version' => $old->version + 1, 'status' => 'amended', 'body' => 'Amended (synthetic).',
            'amendment_reason' => 'race', 'author_id' => $rad->id, 'supersedes_id' => $old->id, 'signed_at' => now()]);

        return Http::response(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'tool_use', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'report_recommendations', 'input' => ['items' => []]]]]);
    }]);
    $before = FollowupItem::where('report_version_id', $old->id)->count();
    expect(fn () => app(AfterSignService::class)->runExtraction($case, $rad, $old))->toThrow(WorkflowException::class);
    expect(FollowupItem::where('report_version_id', $old->id)->count())->toBe($before)
        ->and(AuditEvent::where('imaging_case_id', $case->id)->where('event_type', 'aftersign.extraction_discarded')->exists())->toBeTrue();
});

it('never lets an approval overwrite an item superseded by a concurrent amendment', function () {
    $case = scenarioCase('demo-sp', 'aftersign_example');
    $rad = demoUser('demo-sp', 'radiologist');
    $item = FollowupItem::where('imaging_case_id', $case->id)->where('status', 'AWAITING_REVIEW')->firstOrFail();
    // The amendment lands between the reviewer opening the item and pressing "approve".
    FollowupItem::where('id', $item->id)->update(['status' => 'SUPERSEDED']);
    expect(fn () => app(AfterSignService::class)->approve($item, $rad, ['recipient' => 'referring_physician', 'recommendation' => 'x', 'responsible_role' => 'Referring physician'], ...array_values(reportSeen($case))))
        ->toThrow(WorkflowException::class);
    expect($item->refresh()->status)->toBe('SUPERSEDED');
});
