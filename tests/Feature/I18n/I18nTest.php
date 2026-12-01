<?php

use App\Domain\Agent\Prompts;
use App\Domain\Safety\UrgencyService;
use App\Models\User;
use App\Support\Locale;
use Tests\Support\I18nCatalog;

beforeEach(fn () => seedDemo());

/** Request with the visitor's language cookie (the cookie is not encrypted: it holds no secret). */
function inLocale(string $code)
{
    // withCredentials: JSON requests only send cookies when asked to.
    return test()->withCredentials()->withUnencryptedCookie(Locale::COOKIE, $code);
}

it('has a translation for every UI and server key in pt-BR and es-419 (no missing keys)', function () {
    foreach (I18nCatalog::LOCALES as $locale) {
        expect(I18nCatalog::missing($locale))->toBe([], "Missing {$locale} translations");
    }
});

it('never changes placeholders, numbers, units, codes or DRAFT labels in a translation', function () {
    foreach (I18nCatalog::LOCALES as $locale) {
        foreach (I18nCatalog::dictionary($locale) as $key => $value) {
            preg_match_all('/:[a-zA-Z]+/', $key, $kp);
            preg_match_all('/:[a-zA-Z]+/', $value, $vp);
            expect(collect($vp[0])->sort()->values()->all())->toBe(collect($kp[0])->sort()->values()->all(), "{$locale}: placeholders differ for \"{$key}\"");
            preg_match_all('/\d+(?:[.,]\d+)?/', $key, $kn);
            foreach ($kn[0] as $n) {
                expect(str_contains($value, $n))->toBeTrue("{$locale}: number {$n} lost in \"{$key}\"");
            }
            foreach (['DRAFT', 'mg/dL', 'mL/min', 'URGENT_HANDOFF', 'eGFR', 'SIIM', 'FHIR'] as $token) {
                if (str_contains($key, $token)) {
                    expect(str_contains($value, $token))->toBeTrue("{$locale}: \"{$token}\" lost in \"{$key}\"");
                }
            }
        }
    }
});

it('defaults to American English and shares the locale with the client and <html lang>', function () {
    $this->get('/')->assertOk()->assertInertia(fn ($p) => $p->where('locale', 'en'))->assertSee('<html lang="en">', false);
    inLocale('pt-BR')->get('/')->assertInertia(fn ($p) => $p->where('locale', 'pt-BR')->where('tagline', 'Um paciente. Uma jornada. Uma equipe de cuidado conectada.'))
        ->assertSee('<html lang="pt-BR">', false);
    inLocale('es-419')->get('/')->assertInertia(fn ($p) => $p->where('locale', 'es-419'))->assertSee('<html lang="es-419">', false);
    // Unsupported values fall back to English.
    inLocale('fr')->get('/')->assertInertia(fn ($p) => $p->where('locale', 'en'));
});

it('stores the language per browser, never on shared demo identities, and keeps it across role switches', function () {
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->post(route('locale.update'), ['locale' => 'es-419'])->assertRedirect()->assertCookie(Locale::COOKIE, 'es-419', false);
    expect($nurse->refresh()->locale)->toBeNull(); // shared demo identity untouched

    $this->post(route('locale.update'), ['locale' => 'xx'])->assertSessionHasErrors('locale');

    // Role switch (demo entry logs out and in again): the cookie, not the session, carries the language.
    inLocale('es-419')->post(route('demo.enter', demoUser('demo-sp', 'radiologist')))->assertRedirect();
    inLocale('es-419')->get(route('worklist'))->assertInertia(fn ($p) => $p->where('locale', 'es-419')->where('auth.user.roleLabel', 'Radiólogo(a)'));
});

it('saves the preference on a real (non-demo) account', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('locale.update'), ['locale' => 'pt-BR']);
    expect($user->refresh()->locale)->toBe('pt-BR');
    // Without the cookie (another device), the account preference applies.
    $this->actingAs($user)->get(route('profile.edit'))->assertInertia(fn ($p) => $p->where('locale', 'pt-BR'));
});

it('changing language never changes clinical data, state or version', function () {
    $case = scenarioCase('demo-sp', 'hero');
    $before = [$case->state->value, $case->version, $case->facts()->count()];
    $tech = demoUser('demo-sp', 'technologist');
    foreach (['pt-BR', 'es-419', 'en'] as $code) {
        $this->actingAs($tech)->post(route('locale.update'), ['locale' => $code]);
    }
    $case->refresh();
    expect([$case->state->value, $case->version, $case->facts()->count()])->toBe($before);
});

it('keeps blockers, permissions and actions identical across the three languages (only labels change)', function () {
    $case = scenarioCase('demo-sp', 'worked_example');
    $rad = demoUser('demo-sp', 'radiologist');
    $views = [];
    foreach (['en', 'pt-BR', 'es-419'] as $code) {
        $props = inLocale($code)->actingAs($rad)->get(route('cases.show', $case))->assertOk()->viewData('page')['props'];
        $views[$code] = $props;
    }
    $shape = fn ($p) => [
        collect($p['actions'])->map(fn ($a) => [$a['name'], $a['reasonRequired'], $a['blockedReason'] === null])->all(),
        count($p['blockers']),
        $p['screening']['status'],
        collect($p['screening']['findings'])->pluck('ruleId')->all(),
        collect($p['screening']['findings'])->pluck('outcome')->all(),
        $p['case']['state'],
        $p['case']['version'],
        collect($p['care']['stages'])->pluck('status')->all(),
    ];
    expect($shape($views['pt-BR']))->toBe($shape($views['en']))->and($shape($views['es-419']))->toBe($shape($views['en']));
    // …while the display text really is translated.
    expect($views['pt-BR']['case']['stateLabel'])->not->toBe($views['en']['case']['stateLabel']);
    expect(collect($views['es-419']['screening']['findings'])->pluck('message')->all())->not->toBe(collect($views['en']['screening']['findings'])->pluck('message')->all());
    // Unauthorized stays unauthorized in every language.
    foreach (['en', 'pt-BR', 'es-419'] as $code) {
        inLocale($code)->actingAs(demoUser('demo-us', 'radiologist'))->get(route('cases.show', $case))->assertForbidden();
    }
});

it('translates workflow rejections and validation messages', function () {
    $case = scenarioCase('demo-sp', 'routine');
    inLocale('pt-BR')->actingAs(demoUser('demo-sp', 'nurse'))->post(route('cases.action', [$case, 'start_nursing_review']), ['version' => $case->version - 1])
        ->assertSessionHas('error');
    inLocale('es-419')->actingAs(demoUser('demo-sp', 'nurse'))->post(route('passport.redeem'), ['code' => 'RC-ZZZZZ-ZZZZZ'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'pasaporte'));
    app('auth')->forgetGuards();
    $this->flushSession();
    inLocale('pt-BR')->post(route('login'), ['email' => 'nobody@example.com', 'password' => 'x'])
        ->assertSessionHasErrors(['email' => 'Essas credenciais não correspondem aos nossos registros.']);
});

it('applies the urgent-symptom safety rule in English, Portuguese and Spanish', function () {
    foreach (['I can\'t breathe right now', 'Estou com falta de ar agora', 'No puedo respirar', 'Tengo dolor en el pecho', 'minha garganta está fechando'] as $text) {
        expect(UrgencyService::classify($text))->toBe('current', $text);
    }
    foreach (['Ten years ago I passed out after CT dye', 'Há 10 anos tive falta de ar depois do contraste', 'Hace 5 años me desmayé después del contraste'] as $text) {
        expect(UrgencyService::classify($text))->toBe('past', $text);
    }
    expect(UrgencyService::classify('Tenho uma dúvida sobre o preparo'))->toBeNull();
});

it('raises the urgent handoff from a Portuguese or Spanish patient chat before any AI call', function () {
    config(['radcentria.ai.api_key' => null]);
    foreach (['pt-BR' => 'Estou com falta de ar agora', 'es-419' => 'No puedo respirar'] as $code => $text) {
        $case = scenarioCase('demo-sp', 'hero');
        $case->urgentAlerts()->delete();
        $patient = demoUser('demo-sp', 'patient');
        $state = inLocale($code)->actingAs($patient)->postJson(route('agent.start', $case), ['channel' => 'patient', 'message' => $text])->assertOk()->json();
        expect($state['final']['urgent'])->toBeTrue()
            ->and($state['final']['meta']['kind'])->toBe('safety_rule')
            ->and($case->refresh()->urgentAlerts()->where('status', 'OPEN')->exists())->toBeTrue();
        expect($state['final']['answer'])->not->toContain('What you describe'); // answered in the visitor's language
    }
});

it('blocks clearance-like wording in Portuguese and Spanish, like in English', function () {
    $pattern = (new ReflectionClassConstant(App\Domain\Agent\AgentRunner::class, 'CLEARANCE_PATTERN'))->getValue();
    foreach (['You are cleared for the scan.', 'Você está liberada para o exame.', 'Pode receber o contraste com segurança.', 'Usted está autorizado para el estudio.', 'Puede recibir el contraste con seguridad.', 'No necesita avisar al radiólogo.'] as $text) {
        expect(preg_match($pattern, $text))->toBe(1, $text);
    }
    expect(preg_match($pattern, 'Sua equipe de cuidado vai revisar suas respostas.'))->toBe(0);
});

it('asks the live model to answer in the visitor\'s language with the same safety rules', function () {
    expect(Prompts::system('patient', 'pt-BR'))->toContain('Brazilian Portuguese')->toContain('The same safety rules apply in every language');
    expect(Prompts::system('radiologist', 'es-419'))->toContain('Latin American Spanish');
    expect(Prompts::system('technologist'))->toContain('American English');
    // Marie is an AI assistant, never a person or a clinician.
    expect(Prompts::system('patient'))->toContain('You are Marie')->toContain('not a physician');
});

it('answers offline (scripted) in the visitor\'s language and labels it as not live AI', function () {
    config(['radcentria.ai.api_key' => null]);
    $case = scenarioCase('demo-sp', 'worked_example');
    $state = inLocale('pt-BR')->actingAs(demoUser('demo-sp', 'radiologist'))->postJson(route('agent.start', $case), ['channel' => 'radiologist', 'message' => 'Resuma o caso'])->assertOk()->json();
    expect($state['mode'])->toBe('offline')
        ->and($state['final']['meta']['kind'])->toBe('offline_scripted')
        ->and($state['final']['meta']['model'])->toBeNull()
        ->and($state['final']['answer'])->toContain('Status da triagem')
        ->and($state['final']['limitations'])->toContain('Modo de demonstração offline — roteirizado a partir das regras, não é IA ao vivo.');
});
