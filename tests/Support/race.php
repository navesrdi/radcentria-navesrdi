<?php

/** Shared helpers for real multi-process race tests (file SQLite, independent PHP workers). */

use Illuminate\Support\Facades\Process;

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
