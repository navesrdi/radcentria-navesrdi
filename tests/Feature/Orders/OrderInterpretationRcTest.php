<?php

use App\Domain\Orders\OrderInterpreter;
use App\Domain\Orders\OrderScenarios;
use App\Domain\Orders\OrderService;
use App\Models\ImagingOrder;

/*
 * Release-candidate audit A3 / block 4: contrast and the current request read in context, in three languages, with
 * phrasings that were NOT in the audit (capitalization, punctuation, sentence order, abbreviations, negation,
 * history). A clear "no contrast" is a valid answer, not a gap; ambiguous or conflicting wording blocks confirmation.
 */

beforeEach(fn () => seedDemo());

function rcContrast(string $text): string
{
    $f = app(OrderInterpreter::class)->interpret($text)['contrast_requested'];

    return $f['state'] === 'conflicting' ? 'conflicting' : ($f['value'] ?? 'unknown');
    // values: requested (type not stated) | gadolinium | iodinated | none | unknown | conflicting
}

dataset('contrast phrasings', [
    // audit examples
    ['CT head with IV contrast not requested. Indication: headache.', 'none'],
    ['TC de abdomen con contraste. Contraste: no. Indicación: dolor.', 'conflicting'],
    // explicit requests (EN / PT / ES, abbreviations, capitals)
    ['CT HEAD WITH CONTRAST. Indication: known lesion follow-up.', 'requested'],
    ['ct abd/pelvis w/ iv contrast - indication: pain', 'requested'],
    ['TC de abdome total com contraste EV. Indicação: dor abdominal.', 'requested'],
    ['RM de cerebro con gadolinio. Indicación: control de lesión.', 'gadolinium'],
    ['CT abdomen with and without contrast. Indication: renal mass.', 'requested'],
    ['CT chest. Contrast: yes. Indication: nodule.', 'requested'],
    // explicit "no contrast" (a complete answer)
    ['ct abdomen/pelvis w/o contrast; indication: flank pain', 'none'],
    ['Tomografia de crânio sem contraste. Indicação: cefaleia.', 'none'],
    ['TC de abdome e pelve. Indicação: dor. Contraste não solicitado.', 'none'],
    ['Tomografía de cráneo sin contraste. Indicación: cefalea.', 'none'],
    ['MRI brain. Indication: headache. No gadolinium needed.', 'none'],
    ['Indication: abdominal pain. Exam: CT abdomen and pelvis, non-contrast.', 'none'],
    ['Do not give contrast. CT head. Indication: trauma.', 'none'],
    ['TC crânio. Indicação: AVC. Não usar contraste.', 'none'],
    // history, allergy and lab context are never a request (nor a refusal)
    ['CT abdomen and pelvis. Indication: pain. Previous CT with contrast in 2023 was normal.', 'unknown'],
    ['CT abdomen and pelvis. Indication: pain. History of hives after contrast.', 'unknown'],
    ['CT abdomen and pelvis. No contrast allergy. Indication: pain.', 'unknown'],
    ['CT abdomen pelvis. Indication: pain; creatinine before contrast 0.9.', 'unknown'],
    // ambiguous / conflicting
    ['CT abdomen and pelvis with or without contrast. Indication: pain.', 'conflicting'],
    ['TC de abdome com ou sem contraste, a critério do radiologista. Indicação: dor.', 'conflicting'],
    ['CT abdomen and pelvis with contrast, but do not give IV contrast per requester. Indication: pain.', 'conflicting'],
    ['Resonancia magnética de cerebro sin gadolinio. Contraste: sí. Indicación: cefalea.', 'conflicting'],
]);

it('reads contrast per statement in EN, PT and ES', function (string $text, string $expected) {
    expect(rcContrast($text))->toBe($expected);
})->with('contrast phrasings');

it('proposes a non-contrast base for a clear "no contrast" request and never a non-contrast base for a contrast request', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $svc = app(OrderService::class);
    $nc = $svc->create($nurse->institution, null, $nurse, 'free_text', 'Tomografia de abdome e pelve sem contraste. Indicação: dor em flanco.');
    expect($nc->proposal['base']['code'])->toBe('CT-AP-NC')->and($nc->status)->toBe('protocol_suggested');

    // Audit: a head CT WITH contrast received CT-HEAD-NC. Now: no base, routed to the radiologist.
    $head = $svc->create($nurse->institution, null, $nurse, 'free_text', 'CT head with IV contrast. Indication: known lesion follow-up.');
    expect($head->proposal['base'])->toBeNull()->and($head->status)->toBe('review_required')
        ->and(implode(' ', $head->proposal['limitations']))->toContain('No protocol in the institution catalog matches the stated contrast');

    // Conflicting contrast blocks confirmation until clarified (even if a proposal were forced).
    $c = $svc->create($nurse->institution, null, $nurse, 'free_text', 'TC de abdomen y pelvis con contraste. Contraste: no. Indicación: dolor.');
    expect($c->status)->toBe('needs_info')->and($c->proposal['base'])->toBeNull();
});

it('keeps the FHIR intent: active + proposal / plan / missing intent never become operational orders', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $svc = app(OrderService::class);
    foreach (['proposal', 'plan', 'directive', 'option', null] as $intent) {
        $sr = OrderScenarios::fhirFixtures()['sr-fixture-encephalitis'];
        $sr['status'] = 'active';
        if ($intent === null) {
            unset($sr['intent']);
        } else {
            $sr['intent'] = $intent;
        }
        $m = $svc->fromServiceRequest($sr, 'R5');
        $o = $svc->create($nurse->institution, null, $nurse, 'fhir_fixture', $m['text'], $sr, 'R5', status: $m['status'], intent: $m['intent']);
        expect($o->status)->toBe('not_actionable', (string) $intent)->and(collect($o->history)->first()['note'])->toContain('not an operational order');
    }
    $sr = OrderScenarios::fhirFixtures()['sr-fixture-encephalitis'];
    $m = $svc->fromServiceRequest($sr, 'R5');
    expect($svc->create($nurse->institution, null, $nurse, 'fhir_fixture', $m['text'], $sr, 'R5', status: $m['status'], intent: $m['intent'])->status)->not->toBe('not_actionable');
});

it('keeps the current request apart from prior exams, past urgency and old injuries', function () {
    $i = app(OrderInterpreter::class);
    expect($i->interpret('Prior CT showed a small lesion; MRI brain requested. Indication: lesion characterization.')['modality']['value'])->toBe('MR')
        ->and($i->interpret('Tomografia anterior com achado. Solicito RM de crânio. Indicação: caracterização.')['modality']['value'])->toBe('MR')
        ->and($i->interpret('Indication: abnormal finding on a previous CT. Exam requested: MRI brain.')['modality']['value'])->toBe('MR')
        ->and($i->interpret('Was seen in the emergency department last week. CT head. Priority: routine. Indication: headache.')['priority']['value'])->toBe('routine')
        ->and($i->interpret('RM de crânio. Paciente atendido no pronto-socorro mês passado. Indicação: cefaleia, rotina.')['priority']['value'])->toBe('routine')
        ->and($i->interpret('MRI brain. Indication: headache follow-up after an emergency visit two months ago.')['priority']['state'])->toBe('unknown');

    $nurse = demoUser('demo-sp', 'nurse');
    $svc = app(OrderService::class);
    foreach (['X-ray left ankle. Indication: chronic pain; sprain last year.', 'Radiografia do tornozelo esquerdo. Indicação: dor crônica. Entorse há 3 anos.', 'Radiografía de tobillo izquierdo. Indicación: dolor crónico. Esguince el año pasado.'] as $t) {
        expect(collect($svc->create($nurse->institution, null, $nurse, 'free_text', $t)->proposal['adaptations'])->pluck('id')->all())->toBe([], $t);
    }
    expect(collect($svc->create($nurse->institution, null, $nurse, 'free_text', 'Radiografía de tobillo izquierdo. Indicación: esguince hoy.')->proposal['adaptations'])->pluck('id')->all())->toBe(['xr.mortise']);
    expect(ImagingOrder::count())->toBeGreaterThan(0);
});

it('re-audit: indication in the exam sentence, abbreviations and carpal tunnel variants', function () {
    $i = app(OrderInterpreter::class);
    $a = $i->interpret('CT head without contrast for sudden severe headache.');
    expect($a['indication']['state'])->toBe('documented')->and($a['contrast_requested']['value'])->toBe('none');
    $b = $i->interpret('ct abd/pelvis w/ iv contrast to rule out appendicitis');
    expect($b['body_region']['value'])->toBe('Abdomen/Pelvis')->and($b['indication']['value'])->toContain('appendicitis');
    expect($i->interpret('CT A/P with contrast. Indication: pain.')['body_region']['value'])->toBe('Abdomen/Pelvis')
        ->and($i->interpret('US right wrist for carpal-tunnel symptoms')['modality']['value'])->toBe('US')
        ->and($i->interpret('Ecografía de muñeca derecha: túnel del carpo.')['body_region']['value'])->toBe('Wrist')
        ->and($i->interpret('RM de crânio sem contraste para avaliar cefaleia crônica.')['indication']['state'])->toBe('documented');
});
