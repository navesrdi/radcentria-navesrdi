<?php

namespace App\Domain\Fhir;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Minimal read-only client for the SIIM Hackathon FHIR server (official docs: apikey header,
 * Accept: application/fhir+json, page with _count, honour Retry-After, never crawl, cache results).
 * Any failure returns null so callers switch to labeled offline fixtures — never a faked "live" result.
 */
class SiimFhirClient
{
    public function configured(): bool
    {
        return (string) config('radcentria.siim.api_key') !== '';
    }

    /** @return array{ok: bool, status: ?int, body: ?array, reason: ?string} */
    public function get(string $path, array $query = []): array
    {
        if (! $this->configured()) {
            return ['ok' => false, 'status' => null, 'body' => null, 'reason' => 'no SIIM_API_KEY configured'];
        }
        $url = rtrim((string) config('radcentria.siim.fhir_base_url'), '/').'/'.ltrim($path, '/');
        $cacheKey = 'siim:'.sha1($url.'?'.http_build_query($query));
        if ($cached = Cache::get($cacheKey)) {
            return $cached;
        }

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $res = Http::withHeaders([
                    'apikey' => (string) config('radcentria.siim.api_key'), // never logged or put in a URL
                    'Accept' => 'application/fhir+json',
                ])->timeout(8)->connectTimeout(4)->get($url, $query);
            } catch (ConnectionException) {
                return ['ok' => false, 'status' => null, 'body' => null, 'reason' => 'SIIM server unreachable'];
            }

            if ($res->status() === 429) {
                $wait = (int) $res->header('Retry-After');
                // Within one web request we can only afford a very short wait; otherwise go offline.
                if ($attempt === 1 && $wait > 0 && $wait <= 2) {
                    sleep($wait);

                    continue;
                }

                return ['ok' => false, 'status' => 429, 'body' => null, 'reason' => 'rate limited (429) — try again shortly'];
            }
            if (! $res->successful()) {
                Log::info('SIIM FHIR request failed', ['status' => $res->status(), 'path' => $path]);
                $reason = match (true) {
                    $res->status() === 403 => 'key missing, wrong or expired (403)',
                    $res->status() === 404 => 'not found (404)',
                    $res->status() >= 500 => 'server restarting or overloaded ('.$res->status().')',
                    default => 'HTTP '.$res->status(),
                };

                return ['ok' => false, 'status' => $res->status(), 'body' => null, 'reason' => $reason];
            }

            $out = ['ok' => true, 'status' => $res->status(), 'body' => $res->json(), 'reason' => null];
            Cache::put($cacheKey, $out, now()->addMinutes(30));

            return $out;
        }

        return ['ok' => false, 'status' => null, 'body' => null, 'reason' => 'unavailable'];
    }
}
