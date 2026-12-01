<?php

namespace Tests\Support;

use App\Domain\Cases\FactCatalog;
use App\Domain\Screening\ScreeningEngine;
use App\Models\FollowupItem;

/**
 * Collects every translatable key: literal t('…') calls in the React code, literal __('…') calls in PHP, and the
 * display strings that reach t()/__() through variables (catalog labels, rule messages, trace labels, maps).
 * Used by the i18n test (missing keys fail the build) and by `php tests/Support/i18n-missing.php`.
 */
class I18nCatalog
{
    public const LOCALES = ['pt_BR', 'es_419'];

    /** Strings rendered through t(variable) on the client that are not literal t() calls. */
    private const CLIENT_DYNAMIC = [
        // change kinds, precision, statuses, misc words passed to t()
        'value', 'date', 'unit', 'provenance', 'new', 'month', 'year', 'day', 'missing', 'stale', 'unreliable', 'not_applicable', 'ok',
        'pending', 'in progress', 'completed', 'failed', 'needs clarification', 'no recommendations', 'none found',
        'preliminary', 'final (signed)', 'amended (signed)', 'Referring physician', 'Radiology nurse navigator', 'Radiologist',
        'Acquisition parameters: site-defined — not provided.',
        'no API key configured', 'live call failed', 'request failed', 'SIIM_API_KEY not configured',
        // AfterSign transition names in "Done: :action."
        'approve', 'reject', 'communicate', 'acknowledge physician', 'acknowledge patient', 'resolve',
        // formatValue() answer words
        'Yes', 'No', 'Unknown', 'Mild', 'Moderate', 'Severe', 'Female', 'Male',
    ];

    public static function keys(): array
    {
        $base = dirname(__DIR__, 2);
        $keys = [];

        foreach (self::files($base.'/resources/js', ['ts', 'tsx']) as $file) {
            if (str_contains($file, DIRECTORY_SEPARATOR.'ui'.DIRECTORY_SEPARATOR) && ! str_ends_with($file, 'dialog.tsx')) {
                continue;
            }
            $src = file_get_contents($file);
            preg_match_all('/(?<![\w.])t\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $src, $m);
            foreach ($m[2] as $k) {
                $keys[] = stripcslashes($k);
            }
            // Map values rendered via t(x): label/title/body/blurb keys in object literals and plain map entries.
            preg_match_all('/\b(?:label|title|body|blurb)\s*:\s*\'((?:\\\\.|[^\'])+)\'/', $src, $m2);
            foreach ($m2[1] as $k) {
                $keys[] = stripcslashes($k);
            }
            if (preg_match_all('/const (?:MARIE_SUBTITLES|modalityName|statusText|screeningShort|sourceLabel|reportStatusText|recipientLabel|originLabel|reportStatus)\b[^=]*=\s*\{(.*?)\};/s', $src, $maps)) {
                foreach ($maps[1] as $body) {
                    preg_match_all('/:\s*([\'"])((?:\\\\.|(?!\1).)*)\1/', $body, $vals);
                    foreach ($vals[2] as $k) {
                        $keys[] = stripcslashes($k);
                    }
                }
            }
        }

        foreach (self::files($base.'/app', ['php']) as $file) {
            $src = file_get_contents($file);
            preg_match_all('/__\(\s*\'((?:\\\\.|[^\'])*)\'/', $src, $m);
            foreach ($m[1] as $k) {
                $keys[] = str_replace(["\\'", '\\\\'], ["'", '\\'], $k);
            }
            // __(match (...) { ... => 'Text', ... }) blocks.
            if (preg_match_all('/__\(match \(.*?\{(.*?)\n\s*\}\)/s', $src, $blocks)) {
                foreach ($blocks[1] as $b) {
                    preg_match_all('/=>\s*\'((?:\\\\.|[^\'])*)\'/', $b, $vals);
                    foreach ($vals[1] as $k) {
                        $keys[] = str_replace(["\\'", '\\\\'], ["'", '\\'], $k);
                    }
                }
            }
        }

        // Agent trace labels/details (stored in English, translated where rendered).
        foreach (['app/Domain/Agent/AgentRunner.php', 'app/Domain/Agent/OfflineAgent.php', 'app/Domain/Agent/AgentTools.php'] as $rel) {
            $src = file_get_contents($base.'/'.$rel);
            preg_match_all('/trace\(\$run, \'\w+\', \'((?:\\\\.|[^\'])+)\'(?:, \'((?:\\\\.|[^\'])+)\')?/', $src, $m);
            foreach (array_merge($m[1], $m[2]) as $k) {
                if ($k !== '') {
                    $keys[] = str_replace("\\'", "'", $k);
                }
            }
            preg_match_all('/\[\'([A-Z][^\']+)\', \'([^\']+)\'\]/', $src, $g); // guard [label, detail]
            foreach (array_merge($g[1], $g[2]) as $k) {
                $keys[] = $k;
            }
            preg_match_all('/\], \'([A-Z][^\']+)\'/', $src, $l); // tool result labels
            foreach ($l[1] as $k) {
                $keys[] = $k;
            }
        }
        $keys[] = 'No alert raised for a past event. The patient can press "I have symptoms now" at any time.';

        foreach (FactCatalog::all() as $def) {
            $keys[] = $def['label'];
            $keys[] = $def['group'];
            if ($def['question']) {
                $keys[] = $def['question'];
            }
        }
        foreach (\App\Domain\Protocols\ModalityLibrary::modules() as $m) {
            $keys[] = $m['title'];
            $keys[] = $m['detail'];
        }
        $keys[] = \App\Domain\Protocols\ModalityLibrary::PLACEHOLDER_INDICATION;
        $keys[] = \App\Domain\Protocols\ModalityLibrary::PLACEHOLDER_NOTES;
        $set = ScreeningEngine::describe();
        $keys[] = $set['title'];
        foreach ($set['rules'] as $r) {
            $keys[] = $r['message'];
        }
        foreach (array_merge(FollowupItem::STATUSES, FollowupItem::KINDS) as $label) {
            $keys[] = $label;
        }
        $keys = array_merge($keys, self::CLIENT_DYNAMIC, [(string) config('radcentria.tagline'), (string) config('radcentria.banner')]);

        // Laravel group keys (auth.failed, …) live in lang/<locale>/*.php, not in the JSON dictionaries.
        $keys = array_values(array_unique(array_filter(array_map('trim', $keys), fn ($k) => $k !== '' && preg_match('/[A-Za-z]/', $k) && ! preg_match('/^[a-z]+\.[a-z_]+$/', $k))));
        sort($keys);

        return $keys;
    }

    public static function dictionary(string $locale): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2)."/lang/{$locale}.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    public static function missing(string $locale): array
    {
        $dict = self::dictionary($locale);

        return array_values(array_filter(self::keys(), fn ($k) => ! isset($dict[$k]) || trim((string) $dict[$k]) === ''));
    }

    private static function files(string $dir, array $ext): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (in_array($f->getExtension(), $ext, true)) {
                $out[] = $f->getPathname();
            }
        }
        sort($out);

        return $out;
    }
}
