<?php

/**
 * Concurrency worker for tests (Sprint 5): runs ONE action against a file-based SQLite database in its own PHP
 * process, starting at a shared timestamp, and prints a JSON result. Used to race real workers (two POSTs, or a
 * consume against a revoke). Never touches the app's configured database.
 *
 * php tests/Support/race-worker.php <db-file> <action> <arg> <startAt>
 *   actions: issue <caseRef> | redeem <token> | revoke <caseRef> | reserve <idempotencyKey>
 *            prep_order - | prep_escalated <caseRef> | prep_ready_linked <caseRef>
 *            order_approve <id:version> | order_cancel <id:version> | case_decide <caseRef:version:decision> | acquire <caseRef:version>
 *            urgent_raise <caseRef> | case_decline <caseRef:version>
 */

use App\Domain\Agent\BudgetGuard;
use App\Domain\Demo\ScenarioFactory;
use App\Domain\Orders\OrderService;
use App\Domain\Passport\PassportException;
use App\Domain\Passport\PassportService;
use App\Domain\Safety\UrgencyService;
use App\Domain\Workflow\ClinicalGuard;
use App\Domain\Workflow\WorkflowEngine;
use App\Domain\Workflow\WorkflowException;
use App\Models\ImagingCase;
use App\Models\ImagingOrder;
use App\Models\Protocol;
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

$parts = explode(':', (string) $arg);
$case = fn () => ImagingCase::where('reference', $parts[0])->firstOrFail();
$role = fn (ImagingCase $c, string $r) => User::where('institution_id', $c->institution_id)->where('role', $r)->where('sandbox_key', $c->sandbox_key)->where('is_demo', true)->orderBy('id')->firstOrFail();
$orderText = 'CT abdomen and pelvis with IV contrast. Indication: abdominal pain (race test).';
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
        'prep_order' => (function () use ($orderText) {
            $rad = User::whereHas('institution', fn ($q) => $q->where('slug', 'demo-sp'))->where('role', 'radiologist')->where('is_demo', true)->orderBy('id')->firstOrFail();
            $o = app(OrderService::class)->create($rad->institution, null, $rad, 'free_text', $orderText);

            return ['id' => $o->id, 'version' => $o->version];
        })(),
        'prep_escalated' => (function () use ($case) {
            $f = app(ScenarioFactory::class);
            $c = $f->technologistEscalate($f->nurseValidate($case(), 0.9));

            return ['version' => $c->refresh()->version, 'state' => $c->state->value];
        })(),
        'prep_ready_linked' => (function () use ($case, $role, $orderText) {
            $f = app(ScenarioFactory::class);
            $e = app(WorkflowEngine::class);
            $c = $f->nurseValidate($case(), 0.9);
            // The order is linked BEFORE the authorization (a link after it would outdate the authorization).
            $nurse = $role($c, 'nurse');
            $o = app(OrderService::class)->create($nurse->institution, $c->sandbox_key, $nurse, 'free_text', $orderText);
            $o = app(OrderService::class)->link($o, $nurse, $c, $o->version);
            $c->refresh();
            // Radiologist-led: the radiologist authorizes the protocol, the technologist confirms the safety check.
            $c = $e->perform($c, 'select_protocol', $role($c, 'radiologist'), [
                'protocol_id' => Protocol::where('institution_id', $c->institution_id)->where('code', 'CT-AP-IV')->value('id'),
                'reason' => 'Routine assignment (synthetic race test).',
            ], $c->version);
            $c = $e->perform($c, 'confirm_safety_check', $role($c, 'technologist'), [], $c->version);
            $o->refresh();

            return ['version' => $c->refresh()->version, 'state' => $c->state->value, 'order' => $o->id, 'orderVersion' => $o->version];
        })(),
        'order_approve', 'order_cancel' => (function () use ($parts, $action) {
            $o = ImagingOrder::findOrFail((int) $parts[0]);
            $by = User::where('institution_id', $o->institution_id)->where('role', $action === 'order_approve' ? 'radiologist' : 'nurse')->where('sandbox_key', $o->sandbox_key)->where('is_demo', true)->orderBy('id')->firstOrFail();
            app(OrderService::class)->decide($o, $by, $action === 'order_approve' ? 'approve' : 'cancel', [], 'race '.getmypid(), (int) $parts[1]);

            return ['result' => 'ok'];
        })(),
        'case_decide' => (function () use ($case, $role, $parts) {
            $c = $case();
            $input = ['decision' => $parts[2], 'reason' => 'race '.getmypid(), 'reviewed_findings' => app(ClinicalGuard::class)->reviewableFindingIds($c)];
            if ($parts[2] === 'approve') {
                $input['protocol_id'] = Protocol::where('institution_id', $c->institution_id)->where('code', 'CT-AP-IV')->value('id');
            }
            app(WorkflowEngine::class)->perform($c, 'record_decision', $role($c, 'radiologist'), $input, (int) $parts[1]);

            return ['result' => 'ok'];
        })(),
        'acquire' => (function () use ($case, $role, $parts) {
            $c = $case();
            app(WorkflowEngine::class)->perform($c, 'record_acquisition', $role($c, 'technologist'), [], (int) $parts[1]);

            return ['result' => 'ok'];
        })(),
        'urgent_raise' => (function () use ($case) {
            $c = $case();
            app(UrgencyService::class)->raise($c, User::find($c->patient->user_id), 'patient_button');

            return ['result' => 'ok'];
        })(),
        'case_decline' => (function () use ($case, $role, $parts) {
            $c = $case();
            app(WorkflowEngine::class)->perform($c, 'record_decision', $role($c, 'radiologist'), ['decision' => 'decline', 'reason' => 'race '.getmypid()], (int) $parts[1]);

            return ['result' => 'ok'];
        })(),
    };
} catch (PassportException) {
    $out = ['result' => 'denied'];
} catch (WorkflowException $e) {
    $out = ['result' => $e->getCode() === 409 ? 'stale' : 'refused', 'error' => mb_substr($e->getMessage(), 0, 200)];
} catch (Throwable $e) {
    $out = ['result' => 'error', 'error' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 200)];
}
echo json_encode($out);
