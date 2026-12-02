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

it('Routine guide never asks for an escalation; the radiologist authorizes the protocol (same path in every institution)', function () {
    foreach (['demo-us', 'demo-sp'] as $slug) {
        rcScenario($this, $slug, 'routine');
        $g = rcGuide($this);
        $keys = array_column($g['steps'], 'key');
        expect($keys)->toBe(['sandbox', 'patient', 'nurse', 'rad-assign', 'tech-ready', 'tech-close', 'report', 'followup'])
            ->and(json_encode($g['steps']))->not->toContain('escalation')->not->toContain('standing')
            ->and(collect($g['steps'])->firstWhere('key', 'rad-assign')['role'])->toBe('radiologist')
            ->and(collect($g['steps'])->firstWhere('key', 'rad-assign')['title'])->toContain('Marie');
    }
});

it('Contrast safety: the radiologist reviews Marie\'s recommendation and decides explicitly; the patient step mentions the prior reaction', function () {
    rcScenario($this, 'demo-us', 'ct');
    $g = rcGuide($this);
    expect(array_column($g['steps'], 'key'))->toContain('rad-assign', 'tech-close')->not->toContain('tech-escalate')
        ->and(collect($g['steps'])->firstWhere('key', 'rad-assign')['role'])->toBe('radiologist')
        ->and(collect($g['steps'])->firstWhere('key', 'rad-assign')['detail'])->toContain('routine assignment is blocked')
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
    // Default policy: a physician resolves; the nurse acknowledges, assesses and refers.
    $case = rcScenario($this, 'demo-us', 'urgent');
    $g = rcGuide($this);
    expect(array_column($g['steps'], 'key'))->toBe(['sandbox', 'u-ack', 'u-assess', 'u-refer', 'u-resolve', 'u-resume'])
        ->and(collect($g['steps'])->firstWhere('key', 'u-resolve')['role'])->toBe('radiologist');
    $case->urgentAlerts()->update(['stage' => 'acknowledged']);
    expect(rcGuide($this)['steps'][rcGuide($this)['current']]['key'])->toBe('u-assess');

    // An institution may let nursing resolve after the assessment (institutional option, not a workflow variant).
    $case2 = rcScenario($this, 'demo-us', 'urgent');
    \App\Models\SandboxSetting::updateOrCreate(
        ['sandbox_key' => $case2->sandbox_key, 'institution_id' => $case2->institution_id],
        ['settings' => ['urgent_resolution' => 'nurse_or_radiologist']],
    );
    $case2->update(['policy_snapshot' => null]);
    $g = rcGuide($this);
    expect(array_column($g['steps'], 'key'))->toBe(['sandbox', 'u-ack', 'u-assess', 'u-resolve', 'u-resume'])
        ->and(collect($g['steps'])->firstWhere('key', 'u-resolve')['role'])->toBe('nurse');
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
    // final sprint: mixed current / historical / negated / resolved mentions, each read on its own (EN / PT / ES)
    ['I had chest pain last year, but now I have trouble breathing', 'current'],
    ['My chest pain went away, but now my throat is closing', 'current'],
    ['I am not dizzy anymore but I have chest pain', 'current'],
    ['Chest pain? No. Shortness of breath? Yes, right now.', 'current'],
    ['I do not have chest pain and I am not short of breath', null],
    ['Tive dor no peito ano passado, mas agora estou com falta de ar', 'current'],
    ['Não tenho mais falta de ar, mas estou com dor no peito', 'current'],
    ['A dor no peito passou e não tenho falta de ar', 'past'],
    ['Sem falta de ar. Mas agora a garganta está fechando', 'current'],
    ['Ya no tengo dolor en el pecho, pero ahora me cuesta respirar', 'current'],
    ['Tuve dolor en el pecho hace un año, pero ahora me falta el aire', 'current'],
    ['No tengo falta de aire ni dolor en el pecho', null],
]);

it('the chat safety rule ignores negated and hypothetical mentions and still alerts on current red flags', function (string $text, ?string $expected) {
    expect(UrgencyService::classify($text))->toBe($expected);
})->with('chat mentions');
