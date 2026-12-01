<?php

namespace App\Support;

/**
 * Supported UI locales. The language is a per-visitor preference: independent of institution and preset,
 * and never stored on shared demo identities.
 */
class Locale
{
    /** BCP 47 code (client, <html lang>) => Laravel locale (lang/*.json) */
    public const SUPPORTED = ['en' => 'en', 'pt-BR' => 'pt_BR', 'es-419' => 'es_419'];

    public const COOKIE = 'rc_locale';

    public const LANGUAGE_NAMES = ['en' => 'American English', 'pt-BR' => 'Brazilian Portuguese', 'es-419' => 'Latin American Spanish'];

    public static function isSupported(?string $code): bool
    {
        return $code !== null && array_key_exists($code, self::SUPPORTED);
    }

    /** Current BCP 47 code from the app locale. */
    public static function current(): string
    {
        return array_search(app()->getLocale(), self::SUPPORTED, true) ?: 'en';
    }

    public static function languageName(?string $code = null): string
    {
        return self::LANGUAGE_NAMES[$code ?? self::current()] ?? 'American English';
    }
}
