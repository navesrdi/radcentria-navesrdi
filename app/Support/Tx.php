<?php

namespace App\Support;

use App\Domain\Workflow\WorkflowException;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Transactions with a bounded recovery strategy for SQLite contention (SQLITE_BUSY / "database is locked").
 *
 * SQLite allows one writer at a time. Under WAL, a transaction that read a snapshot and then tries to write after
 * another process committed gets SQLITE_BUSY immediately (the busy timeout cannot help: its snapshot is stale). The
 * safe answer is to roll back and run the WHOLE unit of work again on fresh data: every operation revalidates the
 * current state inside the callback (version compare-and-swap, catalog, guards), so a retry never applies a decision
 * that was based on an obsolete version — it is rejected as stale instead. After a few short attempts the request is
 * refused with a recoverable "updated by another professional" message (409), never a server error, never a silent
 * overwrite. Nested calls join the outer transaction (the outer call owns the retry).
 */
final class Tx
{
    public static function run(Closure $callback, int $attempts = 4): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (QueryException $e) {
                if (! self::isBusy($e)) {
                    throw $e;
                }
                if ($attempt >= $attempts) {
                    Log::warning('Database contention: request refused after bounded retries', ['attempts' => $attempt]);

                    throw WorkflowException::stale();
                }
                usleep(random_int(15, 60) * 1000 * $attempt);
            }
        }
    }

    public static function isBusy(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage());

        return str_contains($m, 'database is locked') || str_contains($m, 'database table is locked')
            || str_contains($m, 'sqlstate[hy000]: general error: 5 ') || str_contains($m, 'sqlite_busy') || str_contains($m, 'database schema has changed');
    }
}
