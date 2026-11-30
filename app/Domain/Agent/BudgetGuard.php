<?php

namespace App\Domain\Agent;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-user rate limit, per-session and daily call caps. When a cap is hit, the agent falls back to
 * the clearly labeled offline mode instead of calling the API.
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

    /** Returns null if a live call is allowed, otherwise the reason for offline mode. */
    public function liveBlockedReason(): ?string
    {
        if (! config('radcentria.ai.api_key')) {
            return 'no API key configured';
        }
        if ((int) session('agent_calls', 0) >= config('radcentria.ai.session_call_cap')) {
            return 'session AI budget reached';
        }
        if ((int) Cache::get($this->dailyKey(), 0) >= config('radcentria.ai.daily_call_cap')) {
            return 'daily AI budget reached';
        }

        return null;
    }

    public function recordCall(): void
    {
        session(['agent_calls' => (int) session('agent_calls', 0) + 1]);
        Cache::add($this->dailyKey(), 0, now()->endOfDay());
        Cache::increment($this->dailyKey());
    }

    private function dailyKey(): string
    {
        return 'agent-calls:'.now()->format('Ymd');
    }
}
