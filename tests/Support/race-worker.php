<?php

/**
 * Concurrency worker for tests (Sprint 5): runs ONE action against a file-based SQLite database in its own PHP
 * process, starting at a shared timestamp, and prints a JSON result. Used to race real workers (two POSTs, or a
 * consume against a revoke). Never touches the app's configured database.
 *
 * php tests/Support/race-worker.php <db-file> <action> <arg> <startAt>
 *   actions: issue <caseRef> | redeem <token> | revoke <caseRef> | reserve <idempotencyKey>
 */

use App\Domain\Agent\BudgetGuard;
use App\Domain\Passport\PassportException;
use App\Domain\Passport\PassportService;
use App\Models\ImagingCase;
use App\Models\QrToken;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

[$_, $db, $action, $arg, $startAt] = $argv + [null, null, null, null, '0'];
foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'ANTHROPIC_API_KEY' => 'race-test', 'SIIM_API_KEY' => ''] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $_SERVER[$k] = $v;
}
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$case = fn () => ImagingCase::where('reference', $arg)->firstOrFail();
$nurse = fn (ImagingCase $c) => User::where('institution_id', $c->institution_id)->where('role', 'nurse')->where('sandbox_key', $c->sandbox_key)->orderBy('id')->firstOrFail();

// Barrier: everyone starts at the same instant.
while (microtime(true) < (float) $startAt) {
    usleep(500);
}

try {
    $out = match ($action) {
        'issue' => ['token' => app(PassportService::class)->issue($case(), null)['token']],
        'redeem' => (function () use ($arg) {
            $qr = QrToken::where('token_hash', PassportService::hash($arg))->firstOrFail();
            $c = $qr->imagingCase;
            app(PassportService::class)->redeem(User::where('institution_id', $c->institution_id)->where('role', 'nurse')->where('sandbox_key', $c->sandbox_key)->orderBy('id')->firstOrFail(), $arg, null);

            return ['result' => 'redeemed'];
        })(),
        'revoke' => (function () use ($case, $nurse) {
            $c = $case();
            app(PassportService::class)->revoke($c, $nurse($c));

            return ['result' => 'revoked'];
        })(),
        'reserve' => ['result' => app(BudgetGuard::class)->reserve($arg, 'marie', null, null) ? 'reserved' : 'refused'],
    };
} catch (PassportException) {
    $out = ['result' => 'denied'];
} catch (Throwable $e) {
    $out = ['result' => 'error', 'error' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 200)];
}
echo json_encode($out);
