<?php

use App\Domain\AfterSign\RecommendationExtractor;

/*
 * Block 9 (independent audit): a conditional Spanish recommendation came out as definitive, and an English amendment
 * updated the interval while the quoted excerpt lost the modality. Conditions, hedges and modality are preserved;
 * conditional guidance is "needs clarification" whatever the model says; excerpts stay verbatim.
 */

function xq(): RecommendationExtractor
{
    return app(RecommendationExtractor::class);
}

it('flags conditional or hedged guidance in EN/PT/ES even when the model says it is explicit', function (string $body, string $excerpt) {
    $items = xq()->validate([['kind' => 'follow_up_imaging', 'excerpt' => $excerpt, 'interval' => null, 'explicit' => true]], $body);
    expect($items)->toHaveCount(1)->and($items[0]['ai_status'])->toBe('needs_clarification');
})->with([
    'ES si … considerar' => ['IMPRESIÓN: Nódulo de 8 mm. Si el nódulo persiste en el control, considerar TC de tórax en 6 meses.', 'Si el nódulo persiste en el control, considerar TC de tórax en 6 meses.'],
    'PT se … pode … a critério' => ['IMPRESSÃO: Derrame discreto. Se os sintomas persistirem, pode ser considerada nova RM em 3 meses, a critério clínico.', 'Se os sintomas persistirem, pode ser considerada nova RM em 3 meses, a critério clínico.'],
    'EN as clinically indicated' => ['IMPRESSION: Small effusion. Follow-up MRI as clinically indicated.', 'Follow-up MRI as clinically indicated.'],
    'EN could' => ['IMPRESSION: Nodule. A follow-up CT could be obtained in 12 months.', 'A follow-up CT could be obtained in 12 months.'],
    'ES podría' => ['IMPRESIÓN: Quiste. Podría realizarse ecografía de control en 6 meses.', 'Podría realizarse ecografía de control en 6 meses.'],
]);

it('keeps definitive guidance definitive, including impersonal PT/ES "se" (Recomenda-se / Se recomienda)', function (string $body, string $excerpt) {
    $items = xq()->validate([['kind' => 'follow_up_imaging', 'excerpt' => $excerpt, 'interval' => null, 'explicit' => true]], $body);
    expect($items[0]['ai_status'])->toBe('extracted');
})->with([
    ['IMPRESSION: Nodule. Recommend follow-up CT chest in 6 months.', 'Recommend follow-up CT chest in 6 months.'],
    ['IMPRESSÃO: Nódulo de 6 mm. Recomenda-se controle por TC de tórax em 12 meses.', 'Recomenda-se controle por TC de tórax em 12 meses.'],
    ['IMPRESIÓN: Quiste de 3 cm. Se recomienda ecografía transvaginal de control en 6 semanas.', 'Se recomienda ecografía transvaginal de control en 6 semanas.'],
]);

it('widens a fragment that dropped its condition to the full verbatim sentence', function () {
    $body = "EXAMEN: TC de tórax (sintético).\nIMPRESIÓN: Nódulo de 8 mm. Si el nódulo persiste en el control, considerar TC de tórax en 6 meses.";
    $items = xq()->validate([['kind' => 'follow_up_imaging', 'excerpt' => 'considerar TC de tórax en 6 meses.', 'interval' => 'en 6 meses', 'explicit' => true]], $body);
    expect($items[0]['excerpt'])->toBe('Si el nódulo persiste en el control, considerar TC de tórax en 6 meses.')
        ->and($items[0]['due_interval'])->toBe('6 meses')
        ->and($items[0]['ai_status'])->toBe('needs_clarification');
});

it('keeps the modality when an amendment changes only the interval (same or adjacent sentence)', function () {
    // Adjacent sentence: the amendment line states the new interval, the previous sentence the modality.
    $body = "EXAM: CT chest (synthetic). AMENDED REPORT.\nIMPRESSION: 6 mm nodule. Recommend follow-up CT chest.\nAMENDMENT: After review of outside images, the follow-up interval is changed to 12 months.";
    $items = xq()->validate([['kind' => 'follow_up_imaging', 'excerpt' => 'the follow-up interval is changed to 12 months.', 'interval' => '12 months', 'explicit' => true]], $body);
    expect($items[0]['excerpt'])->toBe('Recommend follow-up CT chest. AMENDMENT: After review of outside images, the follow-up interval is changed to 12 months.')
        ->and($items[0]['due_interval'])->toBe('12 months')
        ->and(str_contains(preg_replace('/\s+/u', ' ', $body), $items[0]['excerpt']))->toBeTrue();

    // Same sentence: a fragment with the interval but not the modality becomes the whole sentence.
    $body = 'IMPRESSION: 7 mm nodule. ADDENDUM: after comparison with outside images, the recommendation is changed to follow-up CT chest in 3 months.';
    $items = xq()->validate([['kind' => 'follow_up_imaging', 'excerpt' => 'in 3 months.', 'interval' => 'in 3 months', 'explicit' => true]], $body);
    expect($items[0]['excerpt'])->toBe('ADDENDUM: after comparison with outside images, the recommendation is changed to follow-up CT chest in 3 months.');

    // Mirror case (live eval A10): the model quoted the original sentence (modality, no interval); the amendment
    // sentence that only changes the interval is shown with it. The interval is not inferred into the field.
    $body = "IMPRESSION: 6 mm nodule. Recommend follow-up CT chest.\nAMENDMENT: After review of the outside comparison images, the follow-up interval is changed to 12 months.";
    $items = xq()->validate([['kind' => 'follow_up_imaging', 'excerpt' => 'Recommend follow-up CT chest.', 'interval' => null, 'explicit' => true]], $body);
    expect($items[0]['excerpt'])->toBe('Recommend follow-up CT chest. AMENDMENT: After review of the outside comparison images, the follow-up interval is changed to 12 months.')
        ->and($items[0]['due_interval'])->toBeNull();

    // Live eval A10 (second run): the model quoted both sentences but in reverse order. Adjacent whole sentences
    // are rebuilt in report order (exactly the report's text); anything else non-verbatim is still dropped.
    $items = xq()->validate([['kind' => 'follow_up_imaging', 'excerpt' => 'AMENDMENT: After review of the outside comparison images, the follow-up interval is changed to 12 months. Recommend follow-up CT chest.', 'interval' => '12 months', 'explicit' => true]], $body);
    expect($items[0]['excerpt'])->toBe('Recommend follow-up CT chest. AMENDMENT: After review of the outside comparison images, the follow-up interval is changed to 12 months.')
        ->and($items[0]['due_interval'])->toBe('12 months')
        ->and(xq()->inReportOrder('Recommend follow-up CT chest. IMPRESSION: 6 mm nodule.', "IMPRESSION: 6 mm nodule.\nFINDINGS: x.\nRecommend follow-up CT chest."))->toBeNull()
        ->and(xq()->inReportOrder('Recommend follow-up MRI. IMPRESSION: 6 mm nodule.', $body))->toBeNull();
});

it('never invents text: non-verbatim quotes are still dropped and a complete excerpt is left as is', function () {
    $body = 'IMPRESSION: Nodule. Recommend follow-up CT chest in 6 months.';
    expect(xq()->validate([['kind' => 'follow_up_imaging', 'excerpt' => 'Recommend follow-up MRI in 6 months.', 'interval' => '6 months', 'explicit' => true]], $body))->toBe([])
        ->and(xq()->withContext('Recommend follow-up CT chest in 6 months.', $body))->toBe('Recommend follow-up CT chest in 6 months.');
});

it('applies the same rules to the deterministic fallback', function () {
    $items = xq()->rules("IMPRESIÓN: Nódulo de 8 mm. Si el nódulo persiste en el control, considerar TC de tórax en 6 meses.\nRecomenda-se controle por TC de tórax em 12 meses.");
    expect(collect($items)->pluck('ai_status')->all())->toBe(['needs_clarification', 'extracted']);
    $items = xq()->rules("IMPRESSION: 6 mm nodule. Recommend follow-up CT chest.\nAMENDMENT: The follow-up interval is changed to 12 months.");
    $amended = collect($items)->firstWhere('due_interval', '12 months');
    expect($amended['excerpt'])->toContain('CT chest')->toContain('12 months');
});
