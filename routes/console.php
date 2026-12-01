<?php

use App\Domain\Fhir\SiimFhirClient;
use App\Models\ImagingCase;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

Artisan::command('demo:reset', function () {
    if (! config('radcentria.demo_mode') && ! $this->confirm('DEMO_MODE is off. Reset the database anyway?')) {
        return 1;
    }

    $this->call('migrate:fresh', ['--seed' => true, '--force' => true]);
    $this->info('Demo data restored from the synthetic seed.');

    return 0;
})->purpose('Restore the synthetic demo seed (drops all data)');

Artisan::command('siim:check', function () {
    $client = app(SiimFhirClient::class);
    if ($client->keyLooksWrong()) {
        $this->warn('SIIM_API_KEY does not start with "siimrsna_" (event keys do). The key itself is not shown.');
    }
    $r = $client->get('Patient', ['name' => 'SIIM', '_count' => 1]);
    $this->line($r['ok'] ? 'SIIM FHIR: live OK (HTTP '.$r['status'].')' : 'SIIM FHIR: offline — '.$r['reason']);

    return $r['ok'] ? 0 : 1;
})->purpose('Check the SIIM FHIR connection (one request; never prints the key)');

// Sprint 5 (2.1): READ-ONLY report of legacy rows before/after deploying. Run it on the server before deploy.sh
// (it changes nothing). The additive migration quarantines legacy sandbox cases (is_sandbox = 1, no owner).
Artisan::command('legacy:audit', function () {
    $q = fn () => ImagingCase::query();
    $hasQuarantine = Schema::hasColumn('imaging_cases', 'quarantined_at');
    $this->line('shared seed cases (is_sandbox = 0, no sandbox key): '.$q()->where('is_sandbox', false)->whereNull('sandbox_key')->count());
    $this->line('visitor sandbox cases (with sandbox key): '.$q()->whereNotNull('sandbox_key')->count());
    $this->line('legacy sandbox cases without owner (is_sandbox = 1, no key): '.$q()->where('is_sandbox', true)->whereNull('sandbox_key')->count());
    $this->line('quarantined: '.($hasQuarantine ? $q()->whereNotNull('quarantined_at')->count() : 'n/a (migration not applied yet)'));
    $this->line('demo users with sandbox key: '.User::where('is_demo', true)->whereNotNull('sandbox_key')->count());
})->purpose('Read-only report of legacy (pre-isolation) sandbox rows and quarantine status');

// Sprint 5 (2.5): backup / verification helpers used by scripts/deploy.sh, scripts/rollback.sh and the recovery drill.
Artisan::command('db:path', function () {
    $this->line((string) config('database.connections.sqlite.database'));
})->purpose('Print the SQLite database file path (no credentials)');

Artisan::command('db:snapshot {target}', function (string $target) {
    @mkdir(dirname($target), 0775, true);
    if (file_exists($target)) {
        $this->error('Target exists; refusing to overwrite.');

        return 1;
    }
    DB::statement('VACUUM INTO ?', [$target]); // consistent copy, WAL included
    $pdo = new PDO('sqlite:'.$target);
    $ok = $pdo->query('PRAGMA integrity_check')->fetchColumn() === 'ok' && $pdo->query('PRAGMA foreign_key_check')->fetch() === false;
    $this->line($ok ? 'snapshot ok' : 'snapshot FAILED integrity/foreign-key check');

    return $ok ? 0 : 1;
})->purpose('Consistent SQLite snapshot (VACUUM INTO) with integrity and foreign-key checks');

Artisan::command('db:verify {file?}', function (?string $file = null) {
    $path = $file ?: (string) config('database.connections.sqlite.database');
    $pdo = new PDO('sqlite:'.$path);
    $integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
    $fk = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
    $migrations = (int) $pdo->query('select count(*) from migrations')->fetchColumn();
    $this->line("integrity: {$integrity} · foreign-key violations: ".count($fk)." · migrations recorded: {$migrations}");

    return $integrity === 'ok' && $fk === [] ? 0 : 1;
})->purpose('Integrity and foreign-key check of the SQLite database (or a snapshot)');
