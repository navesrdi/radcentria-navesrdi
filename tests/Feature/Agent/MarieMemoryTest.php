<?php

use App\Domain\Agent\AgentRunner;
use App\Models\AgentRun;
use App\Models\ImagingCase;
use App\Models\User;
use App\Support\Locale;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\I18nCatalog;

/*
 * Blocks 6–8: short authorized conversational memory (same case, channel, user and role only), the official case
 * context preloaded into the first message, every deterministic / fallback text in the run's pinned language, and
 * technical codes stripped from the conversation in every language (kept in the audit trace).
 */

beforeEach(function () {
    seedDemo();
    config(['radcentria.ai.api_key' => 'test-key']);
    $GLOBALS['mmBodies'] = [];
    $GLOBALS['mmNext'] = [];
    // One fake for the whole test: records every request body and answers with the next queued reply.
    Http::fake(['api.anthropic.com/*' => function (Request $request) {
        $GLOBALS['mmBodies'][] = json_decode($request->body(), true);
        $next = array_shift($GLOBALS['mmNext']) ?? mmRespond('Default answer.');

        return $next === 'error' ? Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal']], 500) : Http::response($next);
    }]);
});

function mmReply(array $content, string $stop = 'tool_use'): array
{
    return ['id' => 'msg_'.uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 60, 'output_tokens' => 20]];
}

function mmRespond(string $answer, bool $patient = false, array $refs = []): array
{
    $input = $patient
        ? ['answer' => $answer, 'nextSteps' => [], 'needsStaffAttention' => false, 'urgent' => false]
        : ['answer' => $answer, 'relevantCaseFacts' => [], 'unknowns' => [], 'screeningStatus' => 'NOT_EVALUATED', 'proposedNextStep' => '',
            'requiresClinicianReview' => true, 'evidenceReferences' => $refs, 'limitations' => []];

    return mmReply([['type' => 'tool_use', 'id' => 'r'.uniqid(), 'name' => 'respond', 'input' => $input]]);
}

function mmAsk($test, ImagingCase $case, string $message, ?string $locale = null): array
{
    $client = $locale ? $test->withCredentials()->withUnencryptedCookie(Locale::COOKIE, $locale) : $test;
    $state = $client->postJson(route('agent.start', $case), ['message' => $message])->assertOk()->json();
    for ($i = 0; $state['status'] === 'running' && $i < 8; $i++) {
        $state = $test->postJson(route('agent.step', $state['id']))->assertOk()->json();
    }

    return $state;
}

/** Text of every message in the last captured request, by role. */
function mmLastMessages(): array
{
    $body = end($GLOBALS['mmBodies']);

    return array_map(fn ($m) => ['role' => $m['role'], 'text' => implode("\n", array_map(fn ($b) => $b['text'] ?? json_encode($b), (array) $m['content']))], $body['messages']);
}

/** Load the translations waiting in lang/pending/fx-marie.json (applied to lang/*.json at merge time). */
function mmLoadPendingTranslations(): void
{
    $file = base_path('lang/pending/fx-marie.json');
    if (! file_exists($file)) {
        return; // already merged into lang/*.json
    }
    $dir = storage_path('framework/testing/i18n-pending');
    @mkdir($dir, 0775, true);
    $pending = json_decode((string) file_get_contents($file), true);
    foreach (['pt_BR' => 0, 'es_419' => 1] as $locale => $i) {
        file_put_contents("{$dir}/{$locale}.json", json_encode(array_map(fn ($pair) => $pair[$i], $pending), JSON_UNESCAPED_UNICODE));
    }
    app('translator')->addJsonPath($dir);
    app('translator')->setLoaded([]);
}

it('sends the earlier turns of the same conversation to the model, labeled, before the current message (memory)', function () {
    $case = scenarioCase('demo-sp', 'worked_example');
    $this->actingAs(demoUser('demo-sp', 'nurse'));

    $GLOBALS['mmNext'] = [mmRespond('Noted: possible pregnancy reported at the desk, not yet recorded.')];
    mmAsk($this, $case, 'At the desk the patient told me she might be pregnant.');
    $first = mmLastMessages();
    expect($first)->toHaveCount(1)->and($first[0]['text'])->toContain('<official_case_context>')->toContain('might be pregnant');

    $GLOBALS['mmNext'] = [mmRespond('Check a pregnancy test per local protocol.')];
    $state = mmAsk($this, $case, 'Given what I told you, what should I check?');
    $msgs = mmLastMessages();

    expect(array_column($msgs, 'role'))->toBe(['user', 'assistant', 'user']);
    expect($msgs[0]['text'])->toContain('Earlier message in this conversation')->toContain('might be pregnant');
    expect($msgs[1]['text'])->toContain('Your earlier reply')->toContain('not a verified source')->toContain('possible pregnancy reported at the desk');
    expect($msgs[2]['text'])->toContain('<official_case_context>')->toContain('[Current message]')->toContain('Given what I told you');
    expect(array_column($state['trace'], 'label'))->toContain('Earlier turns included');
});

it('labels a patient\'s earlier words as their own unverified report', function () {
    config(['radcentria.ai.model_fast' => 'claude-haiku-5-5']);
    $case = scenarioCase('demo-sp', 'hero');
    $this->actingAs(demoUser('demo-sp', 'patient'));

    $GLOBALS['mmNext'] = [mmRespond('Thank you for telling me.', patient: true)];
    mmAsk($this, $case, 'I get very anxious in closed spaces.');
    $GLOBALS['mmNext'] = [mmRespond('Tell the staff; they can help.', patient: true)];
    mmAsk($this, $case, 'What can help with what I told you?');
    $msgs = mmLastMessages();
    expect($msgs[0]['text'])->toContain('from the patient: their own report, not verified')->toContain('closed spaces');
});

it('keeps only a short window of earlier turns, truncated', function () {
    $case = scenarioCase('demo-sp', 'worked_example');
    $this->actingAs(demoUser('demo-sp', 'nurse'));
    foreach (range(1, AgentRunner::HISTORY_TURNS + 2) as $i) {
        $GLOBALS['mmNext'] = [mmRespond("Answer {$i} ".str_repeat('x', 900))];
        mmAsk($this, $case, "Question {$i}");
    }
    $msgs = mmLastMessages();
    expect($msgs)->toHaveCount(AgentRunner::HISTORY_TURNS * 2 + 1);
    $all = implode("\n", array_column($msgs, 'text'));
    expect($all)->not->toContain('Question 1')->toContain('Question 4')->toContain('Question 5');
    expect(mb_strlen($msgs[1]['text']))->toBeLessThan(800);
});

it('never includes another user\'s, another role\'s or another case\'s turns (isolation)', function () {
    $case = scenarioCase('demo-sp', 'worked_example');
    $nurse = demoUser('demo-sp', 'nurse');
    $otherNurse = new User;
    $otherNurse->forceFill(['name' => 'Second Synthetic Nurse', 'email' => 'nurse2-memory@example.test', 'password' => bcrypt('x'),
        'role' => 'nurse', 'institution_id' => $nurse->institution_id, 'is_demo' => true, 'email_verified_at' => now()])->save();

    // The first nurse talks about something private to her conversation.
    $this->actingAs($nurse);
    $GLOBALS['mmNext'] = [mmRespond('Noted the SECRET-NURSE-ONE detail.')];
    mmAsk($this, $case, 'Remember SECRET-NURSE-ONE.');

    // Same role, same case, different user (the case's nurse slot released so both may open it): nothing carried over.
    ImagingCase::where('id', $case->id)->update(['assigned_nurse_id' => null]);
    $this->actingAs($otherNurse);
    mmAsk($this, $case, 'What did we discuss?');
    expect(mmLastMessages())->toHaveCount(1)->and(json_encode(end($GLOBALS['mmBodies'])))->not->toContain('SECRET-NURSE-ONE');

    // Role switch (radiologist on the same case): nothing carried over.
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    mmAsk($this, $case, 'What did the nurse say?');
    expect(mmLastMessages())->toHaveCount(1)->and(json_encode(end($GLOBALS['mmBodies'])))->not->toContain('SECRET-NURSE-ONE');

    // Same nurse, another case: nothing carried over.
    $this->actingAs($nurse);
    mmAsk($this, scenarioCase('demo-sp', 'mri_example'), 'And here?');
    expect(json_encode(end($GLOBALS['mmBodies'])))->not->toContain('SECRET-NURSE-ONE');

    // Back on the first case, the first nurse gets her own turns back.
    mmAsk($this, $case, 'And now?');
    expect(json_encode(end($GLOBALS['mmBodies'])))->toContain('SECRET-NURSE-ONE');
});

it('preloads the permission-scoped case context so a simple question takes one model call, with sources counted', function () {
    $case = scenarioCase('demo-sp', 'worked_example');
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    // The model cites a source returned by the preloaded deterministic screening, without calling any tool.
    $GLOBALS['mmNext'] = [mmRespond('Prior reaction with unknown severity; radiologist decision needed.', refs: [['sourceId' => 'acr-contrast-allergic-like', 'section' => 'x']])];
    $state = mmAsk($this, $case, 'What is pending?');

    expect($GLOBALS['mmBodies'])->toHaveCount(1)->and($state['steps'])->toBe(1);
    $first = mmLastMessages()[0]['text'];
    expect($first)->toContain('"get_case_context"')->toContain('"evaluate_screening"')->toContain('openBlockers');
    expect(collect($state['trace'])->where('type', 'tool')->pluck('tool')->all())->toContain('get_case_context', 'evaluate_screening');
    expect(array_column($state['final']['evidenceReferences'], 'sourceId'))->toContain('acr-contrast-allergic-like');
    // Tools stay available to the model.
    expect(array_column(end($GLOBALS['mmBodies'])['tools'], 'name'))->toContain('get_case_context', 'evaluate_screening', 'retrieve_evidence');

    // A patient's preloaded context is patient-scoped: no staff-only fields.
    $this->actingAs(demoUser('demo-sp', 'patient'));
    $GLOBALS['mmNext'] = [mmRespond('Hello.', patient: true)];
    mmAsk($this, scenarioCase('demo-sp', 'hero'), 'Hi');
    expect(mmLastMessages()[0]['text'])->toContain('"get_case_context"')->toContain('"get_pending_screening"')
        ->not->toContain('openBlockers')->not->toContain('caseVersion')->not->toContain('"evaluate_screening"');
});

it('writes every fallback and abstention in the run\'s pinned language, whatever the step request\'s language', function () {
    // Root cause of the English fallback in a Spanish conversation: these texts reached __() through variables, so the
    // translation catalog never asked for them. They are literal keys now (the i18n test fails while one is missing).
    expect(I18nCatalog::keys())->toContain(AgentRunner::NEUTRAL_FALLBACK,
        'The assistant reached its step limit without a supported answer.',
        'The assistant declined to answer this request. Please consult the care team directly.',
        'Some details of your exam need to be confirmed by your care team before I can help with this. Please ask the staff at your imaging center.',
        'The case information is inconsistent, so I cannot give guidance on it safely. A professional must review the case record (exam, contrast, protocol and linked order) first.');
    mmLoadPendingTranslations();
    $case = scenarioCase('demo-sp', 'worked_example');
    $this->actingAs(demoUser('demo-sp', 'technologist'));

    // Spanish run; the model answers outside the schema on a later step whose request carries no language (English).
    $GLOBALS['mmNext'] = [mmReply([['type' => 'tool_use', 'id' => 't0', 'name' => 'get_case_status', 'input' => (object) []]]), mmReply([['type' => 'text', 'text' => 'Go ahead.']], 'end_turn')];
    $state = mmAsk($this, $case, '¿Puedo continuar?', 'es-419');
    expect($state['steps'])->toBe(2);
    $es = fn (string $key) => __($key, [], 'es_419');
    expect($state['final']['answer'])->toBe($es(AgentRunner::NEUTRAL_FALLBACK))->not->toBe(AgentRunner::NEUTRAL_FALLBACK)
        ->and($state['final']['limitations'])->toBe([$es('Unstructured reply — not validated against the response schema.')])
        ->and($state['final']['meta']['kind'])->toBe('fallback');

    // A live run that started in Spanish and fails on a later step (English request): scripted answer in Spanish.
    $GLOBALS['mmNext'] = [mmReply([['type' => 'tool_use', 'id' => 't1', 'name' => 'get_case_status', 'input' => (object) []]]), 'error'];
    $state = mmAsk($this, $case, '¿Qué falta?', 'es-419');
    expect($state['mode'])->toBe('offline')->and($state['final']['answer'])->toStartWith('Estado de la evaluación')
        ->and($state['final']['meta']['locale'])->toBe('es-419');

    // Inconsistent case context (deterministic abstention, model not called) for a patient, in Portuguese.
    $hero = scenarioCase('demo-sp', 'hero');
    ImagingCase::where('id', $hero->id)->update(['contrast' => 'iv_gadolinium']); // corrupted: CT recorded with gadolinium
    $this->actingAs(demoUser('demo-sp', 'patient'));
    $calls = count($GLOBALS['mmBodies']);
    $state = mmAsk($this, $hero, 'Posso fazer o exame?', 'pt-BR');
    expect(count($GLOBALS['mmBodies']))->toBe($calls)
        ->and($state['final']['answer'])->toBe(__('Some details of your exam need to be confirmed by your care team before I can help with this. Please ask the staff at your imaging center.', [], 'pt_BR'))
        ->and($state['final']['answer'])->not->toContain('Some details of your exam')
        ->and($state['final']['meta']['locale'])->toBe('pt-BR');

    // The urgent handoff text follows the run's language even when invoked under another locale.
    $run = AgentRun::create(['imaging_case_id' => $hero->id, 'user_id' => demoUser('demo-sp', 'patient')->id, 'role' => 'patient', 'channel' => 'patient',
        'mode' => 'live', 'status' => 'running', 'trace' => [], 'locale' => 'es-419']);
    app()->setLocale('en');
    $done = app(AgentRunner::class)->urgentHandoff($run, $hero, demoUser('demo-sp', 'patient'), 'test');
    expect($done->final['answer'])->toBe(__('What you describe may need urgent attention. An urgent alert was sent to your care team. Please also tell the staff right now, or call your local emergency number / go to the nearest emergency department. Do not wait for a reply here. This app does not replace emergency services.', [], 'es_419'))
        ->not->toStartWith('What you describe');
});

it('strips technical codes from the conversation in every language and keeps them in the audit trace', function () {
    [$pt, , $codes] = AgentRunner::sanitizeAnswer('O conjunto de regras mri-safety v1 se aplica (mri.implant_not_recorded). Avaliei com evaluate_screening e claude-sonnet-5-5; regra gbca.prior_reaction @v1.');
    expect($pt)->not->toContain('mri-safety')->not->toContain('mri.implant_not_recorded')->not->toContain('evaluate_screening')
        ->not->toContain('claude-')->not->toContain('gbca.prior_reaction')->not->toContain('@v1')->not->toContain('  ')->not->toContain(' .');
    expect($codes)->toContain('mri.implant_not_recorded', 'evaluate_screening', 'claude-sonnet-5-5', 'gbca.prior_reaction');

    [$es] = AgentRunner::sanitizeAnswer('Se aplica el conjunto de reglas `ct-iodinated@v1` (DRAFT); ver `get_case_context`. Regla allergy.prior_reaction_unknown.');
    expect($es)->not->toContain('ct-iodinated')->not->toContain('get_case_context')->not->toContain('allergy.')->not->toContain('`');
    [$plain] = AgentRunner::sanitizeAnswer('Per the MRI safety review: the mri-safety rule set applies. eGFR 76 mL/min on 22 Nov, e.g. staff-confirmed.');
    expect($plain)->not->toContain('mri-safety')->toContain('eGFR 76 mL/min')->toContain('e.g. staff-confirmed');

    // Through the pipeline: Portuguese answer and list fields cleaned; the codes stay in the trace.
    $case = scenarioCase('demo-sp', 'worked_example');
    $this->actingAs(demoUser('demo-sp', 'radiologist'));
    $GLOBALS['mmNext'] = [mmReply([['type' => 'tool_use', 'id' => 'r1', 'name' => 'respond', 'input' => [
        'answer' => 'Pela regra ct-iodinated v1, há reação prévia (allergy.prior_reaction).', 'relevantCaseFacts' => ['Reação prévia: sim [allergy.prior_reaction]'],
        'unknowns' => ['Gravidade (allergy.details_incomplete)'], 'screeningStatus' => 'CLINICIAN_REVIEW_REQUIRED', 'proposedNextStep' => '',
        'requiresClinicianReview' => true, 'evidenceReferences' => [], 'limitations' => ['Conjunto de regras mri-safety@v1'],
    ]]])];
    $state = mmAsk($this, $case, 'Resuma', 'pt-BR');
    $shown = json_encode([$state['final']['answer'], $state['final']['relevantCaseFacts'], $state['final']['unknowns'], $state['final']['limitations']], JSON_UNESCAPED_UNICODE);
    expect($shown)->not->toContain('ct-iodinated')->not->toContain('allergy.')->not->toContain('mri-safety');
    $guard = collect($state['trace'])->firstWhere('label', 'Technical codes removed from the answer');
    expect($guard)->not->toBeNull()->and($guard['detail'])->toContain('allergy.prior_reaction')->toContain('ct-iodinated v1');
    expect(AgentRun::find($state['id'])->ruleset_version)->toBe('ct-iodinated@v1');
});
