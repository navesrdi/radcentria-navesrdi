<?php

namespace App\Support;

/**
 * Verifiable version identification (Sprint 5): version, commit and deploy/build date.
 * deploy.sh writes storage/app/release.json on the server; locally the commit is read from .git (no shell call).
 */
class Release
{
    public const VERSION = '0.5.0-sprint5';

    public static function info(): array
    {
        $file = storage_path('app/release.json');
        if (is_file($file) && ($j = json_decode((string) file_get_contents($file), true)) && is_string($j['commit'] ?? null)) {
            return ['version' => self::VERSION, 'commit' => $j['commit'], 'date' => $j['deployedAt'] ?? null, 'dateKind' => 'deployed'];
        }

        return ['version' => self::VERSION, 'commit' => self::gitCommit(), 'date' => null, 'dateKind' => null];
    }

    private static function gitCommit(): ?string
    {
        $head = base_path('.git/HEAD');
        if (! is_file($head)) {
            return null;
        }
        $ref = trim((string) file_get_contents($head));
        if (! str_starts_with($ref, 'ref: ')) {
            return preg_match('/^[0-9a-f]{40}$/', $ref) ? $ref : null;
        }
        $path = base_path('.git/'.substr($ref, 5));
        if (is_file($path)) {
            return trim((string) file_get_contents($path)) ?: null;
        }
        $packed = base_path('.git/packed-refs');
        if (is_file($packed) && preg_match('/^([0-9a-f]{40}) '.preg_quote(substr($ref, 5), '/').'$/m', (string) file_get_contents($packed), $m)) {
            return $m[1];
        }

        return null;
    }
}
