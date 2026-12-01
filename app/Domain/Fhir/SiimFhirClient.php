<?php

namespace App\Domain\Fhir;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Minimal read-only client for the SIIM Hackathon FHIR server, following the official SIIM skill
 * (.claude/skills/siim-hackathon-api/SKILL.md):
 * - `apikey` header from SIIM_API_KEY (never logged, printed or put in a URL); Accept: application/fhir+json
 * - honour Retry-After on 429 and never retry before it; back off 30–60 s on 502/503/504; stop on 403
 *   (cooldowns are shared across requests, so a user clicking again never hammers the server)
 * - page with _count, never crawl; cache what was downloaded
 * - each import makes at most 2 sequential requests (well under the 4-in-flight limit)
 * - aware of the daily reset (03:00 US Eastern, up to 10 min) and the event key expiry
 * Any failure returns ok=false so callers switch to labeled offline fixtures — never a faked "live" result.
 */
class SiimFhirClient
{
    private const COOLDOWN_KEY = 'siim:cooldown';

    public function configured(): bool
    {
        return (string) config('radcentria.siim.api_key') !== '';
    }

    /** True if the key does not look like an event key (siimrsna_…). Never reveals the key. */
    public function keyLooksWrong(): bool
    {
        return $this->configured() && ! str_starts_with((string) config('radcentria.siim.api_key'), 'siimrsna_');
    }

    /** Daily reset: 03:00 US Eastern, unavailable for up to 10 minutes. */
    public static function inResetWindow(?CarbonImmutable $now = null): bool
    {
        $et = ($now ?? CarbonImmutable::now())->setTimezone('America/New_York');

        return $et->hour === 3 && $et->minute < 15;
    }

    /** @return array{ok: bool, status: ?int, body: ?array, reason: ?string} */
    public function get(string $path, array $query = []): array
    {
        if (! $this->configured()) {
            return $this->fail(null, 'no SIIM_API_KEY configured');
        }
        $url = rtrim((string) config('radcentria.siim.fhir_base_url'), '/').'/'.ltrim($path, '/');
        $cacheKey = 'siim:'.sha1($url.'?'.http_build_query($query));
        if ($cached = Cache::get($cacheKey)) {
            return $cached;
        }
        if ($cool = Cache::get(self::COOLDOWN_KEY)) {
            return $this->fail($cool['status'], $cool['reason'].' — waiting until '.CarbonImmutable::createFromTimestamp($cool['until'])->toTimeString().' before contacting the server again');
        }

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $res = Http::withHeaders([
                    'apikey' => (string) config('radcentria.siim.api_key'),
                    'Accept' => 'application/fhir+json',
                ])->timeout(8)->connectTimeout(4)->get($url, $query);
            } catch (ConnectionException) {
                return $this->fail(null, self::inResetWindow() ? 'SIIM daily reset window (03:00 US Eastern, up to 10 min)' : 'SIIM server unreachable', cooldown: 30);
            }

            $status = $res->status();
            if ($status === 429) {
                $wait = self::retryAfterSeconds($res->header('Retry-After'));
                // A single web request can only afford a very short wait; otherwise remember the window and go offline.
                if ($attempt === 1 && $wait <= 2) {
                    sleep(max(1, $wait));

                    continue;
                }

                return $this->fail(429, 'rate limited (429)', cooldown: max($wait, 1));
            }
            if ($status === 403) {
                return $this->fail(403, 'key missing, wrong or expired (403) — event keys stop working Dec 2, 2026 18:00 US Central', cooldown: 600);
            }
            if (in_array($status, [502, 503, 504], true)) {
                $reason = self::inResetWindow() ? "SIIM daily reset window ({$status})" : "server restarting or overloaded ({$status})";

                return $this->fail($status, $reason, cooldown: random_int(30, 60));
            }
            if (! $res->successful()) {
                // 404 / 413 / others: do not retry the same request.
                return $this->fail($status, $status === 404 ? 'not found (404)' : "HTTP {$status}");
            }

            $out = ['ok' => true, 'status' => $status, 'body' => $res->json(), 'reason' => null];
            Cache::put($cacheKey, $out, now()->addMinutes(30));

            return $out;
        }

        return $this->fail(null, 'unavailable');
    }

    /** Retry-After may be delta-seconds or an HTTP-date; default 30 s if missing or unparseable. */
    public static function retryAfterSeconds(?string $header): int
    {
        $header = trim((string) $header);
        if ($header !== '' && ctype_digit($header)) {
            return (int) $header;
        }
        if ($header !== '' && ($ts = strtotime($header)) !== false) {
            return max(0, $ts - time());
        }

        return 30;
    }

    private function fail(?int $status, string $reason, ?int $cooldown = null): array
    {
        if ($cooldown) {
            Cache::put(self::COOLDOWN_KEY, ['status' => $status, 'reason' => $reason, 'until' => time() + $cooldown], $cooldown);
            Log::info('SIIM FHIR unavailable; backing off', ['status' => $status, 'seconds' => $cooldown]);
        }

        return ['ok' => false, 'status' => $status, 'body' => null, 'reason' => $reason];
    }
}
