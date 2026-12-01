<?php

namespace App\Domain\Agent;

use App\Models\AiCallReservation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Paid-AI budget (Sprint 5, P0 2.4). Every live call (Marie step or AfterSign extraction) must first RESERVE a slot:
 *  - atomic: the reservation row is inserted BEFORE the caps are counted, inside one transaction, so concurrent
 *    workers serialize on the write (SQLite) and the count always includes them; over the cap → rolled back;
 *  - limits: global per day, per sandbox per day, per user per day (keyed by identity, not by session, so switching
 *    or clearing sessions does not renew a quota);
 *  - idempotent: the same idempotency key (e.g. run 12, step 3) never counts twice;
 *  - failures are consistent: a failed call keeps its reservation (it may still have been billed) marked "failed".
 * When a cap is hit the caller falls back to the clearly labeled offline mode.
 */
class BudgetGuard
{
    public function tooManyRequests(User $user): bool
    {
        $key = 'agent-rate:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return true;
        }
        RateLimiter::hit($key, 60);

        return false;
    }

    /** Read-only pre-check (no reservation). Null when a live call may be attempted. */
    public function liveBlockedReason(?User $user = null): ?string
    {
        if (! config('radcentria.ai.api_key')) {
            return 'no API key configured';
        }
        $period = now()->format('Ymd');
        if (AiCallReservation::where('period', $period)->count() >= (int) config('radcentria.ai.daily_call_cap')) {
            return 'daily AI budget reached';
        }
        if ($user?->sandbox_key && AiCallReservation::where('period', $period)->where('sandbox_key', $user->sandbox_key)->count() >= (int) config('radcentria.ai.sandbox_daily_call_cap')) {
            return 'sandbox AI budget reached';
        }
        if ($user && AiCallReservation::where('period', $period)->where('user_id', $user->id)->count() >= (int) config('radcentria.ai.session_call_cap')) {
            return 'user AI budget reached';
        }

        return null;
    }

    /** Atomically reserve one live call. Returns false when any cap would be exceeded. */
    public function reserve(string $idempotencyKey, string $feature, ?User $user, ?string $sandboxKey): bool
    {
        if (! config('radcentria.ai.api_key')) {
            return false;
        }
        $period = now()->format('Ymd');
        $sandboxKey ??= $user?->sandbox_key;
        try {
            return DB::transaction(function () use ($idempotencyKey, $feature, $user, $sandboxKey, $period) {
                $existing = AiCallReservation::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    // Same step retried: never counted twice, and never sent twice (a used reservation is spent).
                    return $existing->status === 'reserved';
                }
                // Write first (takes the write lock), then count: concurrent reservations always see each other.
                $row = AiCallReservation::create(['idempotency_key' => $idempotencyKey, 'period' => $period, 'sandbox_key' => $sandboxKey, 'user_id' => $user?->id, 'feature' => $feature]);
                $over = AiCallReservation::where('period', $period)->count() > (int) config('radcentria.ai.daily_call_cap')
                    || ($sandboxKey && AiCallReservation::where('period', $period)->where('sandbox_key', $sandboxKey)->count() > (int) config('radcentria.ai.sandbox_daily_call_cap'))
                    || ($user && AiCallReservation::where('period', $period)->where('user_id', $user->id)->count() > (int) config('radcentria.ai.session_call_cap'));
                if ($over) {
                    $row->delete();

                    return false;
                }

                return true;
            });
        } catch (QueryException $e) {
            // Unique-key race: another worker reserved the same key first; that worker sends, this one does not.
            return false;
        }
    }

    public function markSent(string $idempotencyKey): void
    {
        AiCallReservation::where('idempotency_key', $idempotencyKey)->update(['status' => 'sent']);
    }

    public function markFailed(string $idempotencyKey): void
    {
        AiCallReservation::where('idempotency_key', $idempotencyKey)->update(['status' => 'failed']);
    }

    /** @deprecated kept for callers outside the reservation flow; prefer reserve(). */
    public function recordCall(): void {}
}
