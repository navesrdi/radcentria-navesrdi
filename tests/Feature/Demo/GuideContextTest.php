<?php

use App\Domain\Safety\UrgencyService;
use App\Models\FollowupItem;
use App\Models\ImagingCase;
use App\Models\Institution;

/*
 * Release-candidate audit B2/B3 + UX block: the judge guide derives its steps from the scenario, the workflow
 * example, the role and the real case state; AfterSign distinguishes approved / sent / received / follow-up; the
 * chat safety rule does not alert on negated or hypothetical mentions, and still alerts on current red flags.
 */

beforeEach(fn () => seedDemo());

function rcScenario($test, string $slug, string $scenario): ImagingCase
{
    $test->post(route('demo.sandbox'), ['institution_id' => Institution::where('slug', $slug)->value('id'), 'scenario' => $scenario])->assertRedirect();

    return ImagingCase::where('is_sandbox', true)->latest('id')->firstOrFail();
}

function rcGuide($test): array
{
    $guide = null;
    $test->get(route('home'))->assertInertia(function ($p) use (&$guide) {
        $guide = $p->toArray()['props']['demoGuide'];

        return $p;
    });

    return $guide;
}

it('Protocol Intelligence guide is about the requisition, never about contrast pre-screening', function () {
    rcScenario($this, 'demo-sp', 'protocol');
    $g = rcGuide($this);
    $text = json_encode(array_column($g['steps'], 'title')).json_encode(array_column($g['steps'], 'detail'));
    expect(array_column($g['steps'], 'key'))->toBe(['sandbox', 'pi-read', 'pi-decide', 'pi-try'])
        ->and($text)->not->toContain('hives')->not->toContain('prior reaction')->not->toContain('pre-screening')
        ->and($g['steps'][$g['current']]['role'])->toBe('radiologist');
});

it('Routine guide never asks for an escalation; each workflow example has its own routine path', function () {
    rcScenario($this, 'demo-sp', 'routine');
    $sp = rcGuide($this);
    $keys = array_column($sp['steps'], 'key');
    expect($keys)->not->toContain('tech-escalate')->not->toContain('rad-decide')->toContain('tech-ready')
        ->and(json_encode($sp['steps']))->not->toContain('escalation');

    rcScenario($this, 'demo-us', 'routine');
    $us = rcGuide($this);
    expect(array_column($us['steps'], 'key'))->toContain('rad-assign')->not->toContain('tech-escalate')
        ->and(collect($us['steps'])->firstWhere('key', 'rad-assign')['title'])->toContain('routine');
});

it('Contrast safety keeps its escalation path, and the patient step mentions the prior reaction', function () {
    rcScenario($this, 'demo-sp', 'ct');
    $g = rcGuide($this);
    expect(array_column($g['steps'], 'key'))->toContain('tech-escalate', 'rad-decide')
        ->and(collect($g['steps'])->firstWhere('key', 'patient')['detail'])->toContain('prior reaction');
});

it('AfterSign is not "complete" when only sent: approved, sent, received and follow-up are distinct', function () {
    $case = rcScenario($this, 'demo-sp', 'aftersign');
    $g = rcGuide($this);
    expect(array_column($g['steps'], 'key'))->toBe(['sandbox', 'as-approve', 'as-send', 'as-ack', 'as-patient'])->and($g['current'])->toBe(1);

    FollowupItem::where('imaging_case_id', $case->id)->update(['status' => 'COMMUNICATED', 'approved_at' => now(), 'communicated_at' => now()]);
    $g = rcGuide($this);
    expect($g['steps'][$g['current']]['key'])->toBe('as-ack')->and($g['completion'])->toBeNull();

    FollowupItem::where('imaging_case_id', $case->id)->update(['status' => 'FOLLOW_UP_PENDING', 'physician_ack_at' => now(), 'patient_ack_at' => now()]);
    $g = rcGuide($this);
    expect($g['current'])->toBeNull()->and($g['completion'])->toContain('follow-up stays pending');
});

it('the urgent scenario guide follows the real alert stage and policy', function () {
    $case = rcScenario($this, 'demo-sp', 'urgent');
    $g = rcGuide($this);
    expect(array_column($g['steps'], 'key'))->toBe(['sandbox', 'u-ack', 'u-assess', 'u-resolve', 'u-resume'])
        ->and(collect($g['steps'])->firstWhere('key', 'u-resolve')['role'])->toBe('nurse');
    $case->urgentAlerts()->update(['stage' => 'acknowledged']);
    expect(rcGuide($this)['steps'][rcGuide($this)['current']]['key'])->toBe('u-assess');
});

dataset('chat mentions', [
    ['No chest pain, just a question about fasting.', null],
    ["I don't have shortness of breath.", null],
    ['Não tenho falta de ar.', null],
    ['Sin dolor en el pecho, gracias.', null],
    ['What should I do if I have chest pain during the scan?', null],
    ['E se eu desmaiar no exame?', null],
    ['¿Qué hago si tengo falta de aire?', null],
    ['I have chest pain right now', 'current'],
    ['Estou com falta de ar agora', 'current'],
    ['Tengo dolor en el pecho ahora', 'current'],
    ['No fever. But I have chest pain now.', 'current'],
    ['What should I do? I have chest pain right now', 'current'],
    ['I had trouble breathing after a CT dye about ten years ago', 'past'],
    // re-audit: every mention is read in its own clause, not only the first one of the sentence
    ["I don't have chest pain but I can't breathe now", 'current'],
    ['Não tenho dor no peito, mas estou com falta de ar agora', 'current'],
    ['No tengo dolor en el pecho pero no puedo respirar ahora', 'current'],
    ['I had chest pain this morning but it went away', 'past'],
    ['Tive falta de ar ontem, já passou', 'past'],
    ['Tuve dolor en el pecho, ya pasó', 'past'],
    ['No shortness of breath, no chest pain.', null],
    ['If I faint, who helps me? My throat is closing now.', 'current'],
    ['Ya no puedo respirar', 'current'],
    ['I can no longer breathe', 'current'],
    ['Já não consigo respirar', 'current'],
]);

it('the chat safety rule ignores negated and hypothetical mentions and still alerts on current red flags', function (string $text, ?string $expected) {
    expect(UrgencyService::classify($text))->toBe($expected);
})->with('chat mentions');
