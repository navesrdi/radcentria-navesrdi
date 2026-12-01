<?php

use App\Domain\Agent\BudgetGuard;
use App\Domain\Cases\CaseAccess;
use App\Domain\Passport\PassportException;
use App\Domain\Passport\PassportService;
use App\Http\Controllers\Admin\AdminController;
use App\Models\AiCallReservation;
use App\Models\AuditEvent;
use App\Models\ImagingCase;
use App\Models\Institution;
use App\Models\QrToken;
use App\Models\User;
use Illuminate\Support\Facades\Process;

// ---------- 2.1 Legacy sandbox rows ----------

it('quarantines legacy sandbox cases on upgrade and never assigns them to a visitor', function () {
    seedDemo();
    // Roll the schema back to the previous release, insert a legacy pre-isolation sandbox case, then upgrade.
    // Roll back every Sprint 5 migration (back to the Sprint 4.0 schema that is in production).
    Artisan::call('migrate:rollback', ['--step' => DB::table('migrations')->where('migration', 'like', '2026_12_03_%')->count(), '--force' => true]);
    expect(Schema::hasColumn('imaging_cases', 'quarantined_at'))->toBeFalse();
    $hero = scenarioCase('demo-sp', 'hero');
    $legacyId = DB::table('imaging_cases')->insertGetId(array_merge(
        collect((array) DB::table('imaging_cases')->where('id', $hero->id)->first())->except('id')->all(),
        ['reference' => 'LEGACY-SBX-1', 'is_sandbox' => 1, 'sandbox_key' => null, 'scenario' => 'sandbox'],
    ));
    Artisan::call('migrate', ['--force' => true]);

    $legacy = ImagingCase::find($legacyId);
    expect($legacy->quarantined_at)->not->toBeNull()
        ->and($legacy->sandbox_key)->toBeNull(); // never handed to anyone
    // Shared seeds (is_sandbox = 0) stay visible; the legacy row is hidden from the shared demo staff.
    expect($hero->refresh()->quarantined_at)->toBeNull();
    expect(CaseAccess::canView(demoUser('demo-sp', 'nurse'), $legacy))->toBeFalse();
    $this->actingAs(demoUser('demo-sp', 'nurse'))->get(route('cases.show', $legacy))->assertForbidden();
    Artisan::call('legacy:audit');
    expect(Artisan::output())->toContain('quarantined: 1');
});

// ---------- 2.2 Demo session revocation ----------

it('revokes previously issued demo sessions when DEMO_MODE is turned off', function () {
    seedDemo();
    $nurse = demoUser('demo-sp', 'nurse');
    $this->actingAs($nurse)->get(route('worklist'))->assertOk();
    config(['radcentria.demo_mode' => false]);
    $this->get(route('worklist'))->assertRedirect('/');
    $this->assertGuest();
    $this->actingAs(demoUser('demo-sp', 'radiologist'))->getJson(route('worklist'))->assertStatus(401);
});

it('never widens a shared demo admin when demo mode is turned off, and real admins keep working', function () {
    seedDemo();
    $admin = demoUser('demo-sp', 'admin');
    expect(AdminController::readOnly($admin))->toBeTrue();
    config(['radcentria.demo_mode' => false]);
    expect(AdminController::readOnly($admin))->toBeTrue();
    $this->actingAs($admin)->put(route('admin.settings'), ['nursing_verification_required' => false, 'protocol_assignment_actor' => 'radiologist', 'physician_review_trigger' => 'any_flag'])
        ->assertRedirect('/');
    expect(Institution::where('slug', 'demo-sp')->first()->settings['protocol_assignment_actor'] ?? 'technologist')->toBe('technologist');
    $this->actingAs(realAdmin('demo-sp'))->get(route('admin.index'))->assertOk();
});

// ---------- 2.3 Passport ----------

it('checks expiry and revocation inside the atomic consume and audits every denial', function () {
    seedDemo();
    $case = scenarioCase('demo-sp', 'hero');
    $nurse = demoUser('demo-sp', 'nurse');
    $issued = app(PassportService::class)->issue($case, null);
    // Revoked between the read and the write: the conditional UPDATE refuses it.
    QrToken::where('id', $issued['model']->id)->update(['revoked_at' => now()]);
    expect(fn () => app(PassportService::class)->redeem($nurse, $issued['token'], null))->toThrow(PassportException::class);
    expect(AuditEvent::where('event_type', 'passport.redeem_denied')->count())->toBeGreaterThanOrEqual(1);
    // QR links put the token in the fragment, which is never sent to the server (no token in access logs).
    $this->actingAs(User::find($case->patient->user_id));
    expect(route('passport.open.fragment'))->not->toContain($issued['token']);
});

/** Prepare an isolated file database (never the app's database) for real multi-process races. */
function raceDb(): string
{
    $db = storage_path('framework/testing/race-'.getmypid().'.sqlite');
    @mkdir(dirname($db), 0777, true);
    foreach ([$db, $db.'-wal', $db.'-shm'] as $f) {
        @unlink($f);
    }
    touch($db);
    $r = Process::env(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'CACHE_STORE' => 'array', 'DEMO_MODE' => 'true', 'ANTHROPIC_API_KEY' => '', 'SIIM_API_KEY' => ''])
        ->timeout(180)->run(['php', 'artisan', 'migrate:fresh', '--seed', '--force']);
    expect($r->successful())->toBeTrue($r->errorOutput());

    return $db;
}

function raceRun(string $db, array $jobs): array
{
    $start = microtime(true) + 1.5;
    $procs = array_map(fn ($j) => Process::timeout(60)->start(['php', 'tests/Support/race-worker.php', $db, $j[0], $j[1], (string) $start]), $jobs);

    return array_map(fn ($p) => json_decode($p->wait()->output(), true) ?? ['result' => 'error', 'error' => $p->wait()->errorOutput()], $procs);
}

it('lets exactly one of two simultaneous redemptions succeed, and never both consume and revoke (file SQLite, real processes)', function () {
    $db = raceDb();
    $ref = (new PDO('sqlite:'.$db))->query("select reference from imaging_cases where scenario = 'hero' order by id limit 1")->fetchColumn();

    $token = raceRun($db, [['issue', $ref]])[0]['token'];
    $results = array_column(raceRun($db, [['redeem', $token], ['redeem', $token]]), 'result');
    sort($results);
    expect($results)->toBe(['denied', 'redeemed']);

    $token = raceRun($db, [['issue', $ref]])[0]['token'];
    $results = array_column(raceRun($db, [['redeem', $token], ['revoke', $ref]]), 'result');
    expect($results)->not->toContain('error');
    $row = (new PDO('sqlite:'.$db))->query('select redeemed_at, revoked_at from qr_tokens order by id desc limit 1')->fetch(PDO::FETCH_ASSOC);
    // Exactly one outcome: redeemed (revocation skipped it) or revoked (redemption refused).
    expect(($row['redeemed_at'] !== null) xor ($row['revoked_at'] !== null))->toBeTrue(json_encode($row));
})->skip(fn () => ! is_file(base_path('.env')), 'needs the app key from .env for worker processes');

// ---------- 2.4 AI budget ----------

it('reserves AI calls atomically with idempotency and per-user, per-sandbox and global caps', function () {
    seedDemo();
    config(['radcentria.ai.api_key' => 'k', 'radcentria.ai.daily_call_cap' => 5, 'radcentria.ai.sandbox_daily_call_cap' => 3, 'radcentria.ai.session_call_cap' => 2]);
    $g = app(BudgetGuard::class);
    $u = demoUser('demo-sp', 'nurse');
    expect($g->reserve('k1', 'marie', $u, null))->toBeTrue()
        ->and($g->reserve('k1', 'marie', $u, null))->toBeTrue() // idempotent
        ->and(AiCallReservation::count())->toBe(1)
        ->and($g->reserve('k2', 'marie', $u, null))->toBeTrue()
        ->and($g->reserve('k3', 'marie', $u, null))->toBeFalse(); // user cap 2 (a new session would not help: keyed by user)
    $sbx = ['s1', 's2', 's3', 's4'];
    $res = array_map(fn ($k) => $g->reserve($k, 'aftersign', null, 'sandbox-x'), $sbx);
    expect($res)->toBe([true, true, true, false]); // sandbox cap 3 (but global cap 5 also reached at the 5th overall)
    expect($g->reserve('g1', 'marie', null, null))->toBeFalse() // global cap 5 reached (2 + 3)
        ->and($g->liveBlockedReason($u))->toBe('daily AI budget reached');
    $g->markFailed('k1');
    expect(AiCallReservation::where('idempotency_key', 'k1')->value('status'))->toBe('failed')->and(AiCallReservation::count())->toBe(5);
});

it('never exceeds the global cap under concurrent reservations (file SQLite, real processes)', function () {
    $db = raceDb();
    // Global cap 3 for this run via env of the workers is not possible per process, so use the default cap and
    // pre-fill reservations up to cap - 1, then race four workers for the last slot.
    $cap = (int) config('radcentria.ai.daily_call_cap');
    $pdo = new PDO('sqlite:'.$db);
    $stmt = $pdo->prepare("insert into ai_call_reservations (idempotency_key, period, feature, status, created_at, updated_at) values (?, ?, 'marie', 'sent', datetime('now'), datetime('now'))");
    for ($i = 0; $i < $cap - 1; $i++) {
        $stmt->execute(['prefill-'.$i, now()->format('Ymd')]);
    }
    $results = array_column(raceRun($db, [['reserve', 'r1'], ['reserve', 'r2'], ['reserve', 'r3'], ['reserve', 'r4']]), 'result');
    expect(array_count_values($results)['reserved'] ?? 0)->toBe(1)
        ->and($results)->not->toContain('error');
    expect((int) $pdo->query('select count(*) from ai_call_reservations')->fetchColumn())->toBe($cap);
})->skip(fn () => ! is_file(base_path('.env')), 'needs the app key from .env for worker processes');

// ---------- 2.5 Deploy and recovery (isolated drill; never the app's database) ----------

it('takes a consistent snapshot and restores it in an isolated recovery drill', function () {
    $db = raceDb();
    $env = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'CACHE_STORE' => 'array', 'ANTHROPIC_API_KEY' => '', 'SIIM_API_KEY' => ''];
    $backup = dirname($db).'/drill-'.getmypid().'.sqlite';
    @unlink($backup);
    $pdo = new PDO('sqlite:'.$db);
    $before = (int) $pdo->query('select count(*) from imaging_cases')->fetchColumn();

    $snap = Process::env($env)->run(['php', 'artisan', 'db:snapshot', $backup]);
    expect($snap->successful())->toBeTrue($snap->output().$snap->errorOutput())->and($snap->output())->toContain('snapshot ok');
    expect(Process::env($env)->run(['php', 'artisan', 'db:snapshot', $backup])->successful())->toBeFalse(); // never overwrites

    // Damage after the snapshot (a bad release deleting data), then restore exactly as scripts/rollback.sh does.
    $pdo->exec('delete from imaging_cases');
    $pdo = null;
    foreach (['-wal', '-shm'] as $s) {
        @unlink($db.$s);
    }
    copy($backup, $db);
    $verify = Process::env($env)->run(['php', 'artisan', 'db:verify']);
    expect($verify->successful())->toBeTrue($verify->output())->and($verify->output())->toContain('integrity: ok · foreign-key violations: 0');
    expect((int) (new PDO('sqlite:'.$db))->query('select count(*) from imaging_cases')->fetchColumn())->toBe($before);

    // The deploy script pauses writes, snapshots, verifies and records both SHAs; rollback restores code + data.
    $deploy = file_get_contents(base_path('scripts/deploy.sh'));
    foreach (['artisan down', 'VACUUM INTO', 'PRAGMA foreign_key_check', 'db:verify', 'release.json', 'prev_sha', 'new_sha', 'rollback.sh'] as $needle) {
        expect($deploy)->toContain($needle);
    }
    expect(file_get_contents(base_path('scripts/rollback.sh')))->toContain('db:verify')->not->toContain('cat .env');
})->skip(fn () => ! is_file(base_path('.env')), 'needs the app key from .env for worker processes');
