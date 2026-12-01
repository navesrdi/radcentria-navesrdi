<?php

use App\Domain\AfterSign\RecommendationExtractor;
use App\Support\Release;

beforeEach(fn () => seedDemo());

it('labels DRAFT the same way everywhere: RASCUNHO (DRAFT) and BORRADOR (DRAFT)', function () {
    foreach (['pt_BR' => 'RASCUNHO (DRAFT)', 'es_419' => 'BORRADOR (DRAFT)'] as $locale => $label) {
        $dict = json_decode(file_get_contents(lang_path("{$locale}.json")), true);
        $bad = collect($dict)->filter(fn ($v, $k) => str_contains($k, 'DRAFT') && ! str_contains($v, $label))->keys()->all();
        expect($bad)->toBe([], "{$locale}: DRAFT not shown as {$label}");
    }
});

it('extracts explicit recommendations from Portuguese and Spanish reports offline, and respects negations', function () {
    $x = app(RecommendationExtractor::class);
    $pt = $x->rules('IMPRESSÃO: Nódulo renal direito. Recomenda-se ultrassonografia de controle em 3 meses. Não há necessidade de seguimento para o cisto hepático.');
    expect($pt)->toHaveCount(1)->and($pt[0]['kind'])->toBe('follow_up_imaging')->and($pt[0]['due_interval'])->toBe('em 3 meses');
    $es = $x->rules('IMPRESIÓN: Lesión renal derecha. Se recomienda ecografía de control en 6 meses. Correlación clínica sugerida.');
    expect(collect($es)->pluck('kind')->all())->toBe(['follow_up_imaging', 'clinical_evaluation'])->and($es[0]['due_interval'])->toBe('en 6 meses');
    $en = $x->rules('IMPRESSION: Follow-up renal ultrasound in 3 months is recommended. No follow-up is required for the liver cyst.');
    expect($en)->toHaveCount(1);
    // Excerpts stay verbatim; the drafted messages follow the reviewer's language.
    app()->setLocale('pt_BR');
    $item = $x->rules('Recomenda-se ultrassonografia de controle em 3 meses.')[0];
    expect($item['excerpt'])->toBe('Recomenda-se ultrassonografia de controle em 3 meses.')
        ->and($item['recommendation'])->toStartWith('O laudo radiológico assinado inclui esta recomendação');
});

it('shows exam names and the evidence rule messages in the visitor language', function () {
    $case = scenarioCase('demo-sp', 'routine');
    $this->withUnencryptedCookie('rc_locale', 'pt-BR')->actingAs(demoUser('demo-sp', 'nurse'))->get(route('cases.show', $case))
        ->assertInertia(fn ($p) => $p->where('case.examName', 'TC de abdome e pelve com contraste intravenoso'));
    $this->withUnencryptedCookie('rc_locale', 'es-419')->actingAs(demoUser('demo-sp', 'radiologist'))->get(route('evidence'))
        ->assertInertia(fn ($p) => $p->where('ruleset.rules', fn ($rules) => collect($rules)->firstWhere('id', 'scope.exam')['message'] === 'Este conjunto de reglas cubre solo TC con contraste yodado IV.'));
});

it('switches language back to the same page without relying on the Referer, and never redirects off-site', function () {
    $this->post(route('locale.update'), ['locale' => 'pt-BR', 'redirect' => '/about'])->assertRedirect('/about')->assertCookie('rc_locale', 'pt-BR', false);
    foreach (['//evil.example/x', 'https://evil.example', '/\evil.example', "/ok\r\nLocation: https://evil.example"] as $bad) {
        $r = $this->post(route('locale.update'), ['locale' => 'es-419', 'redirect' => $bad]);
        expect($r->headers->get('Location'))->not->toContain('evil.example');
    }
});

it('gives the landing page the release identification and keeps the demo entries', function () {
    $this->get('/')->assertOk()->assertInertia(fn ($p) => $p->component('welcome')->where('release.version', Release::VERSION)->has('institutions', 2));
});
