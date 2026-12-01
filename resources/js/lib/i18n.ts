import { router, usePage } from '@inertiajs/react';

/**
 * Static UI translations (no LLM involved). One JSON dictionary per locale in /lang, shared with Laravel's __().
 * Keys are the American English source strings; a missing key falls back to English, never to an empty string.
 * Placeholders use Laravel's ":name" syntax. Identifiers, enums, clinical states and permissions never go
 * through t(): only their display labels do.
 */
export type Locale = 'en' | 'pt-BR' | 'es-419';

export const LOCALES: { code: Locale; native: string; intl: string }[] = [
    { code: 'en', native: 'English', intl: 'en-US' },
    { code: 'pt-BR', native: 'Português', intl: 'pt-BR' },
    { code: 'es-419', native: 'Español', intl: 'es-419' },
];

type Dict = Record<string, string>;

const loaders = import.meta.glob<{ default: Dict }>('../../../lang/*.json');
const dicts: Partial<Record<Locale, Dict>> = { en: {} };
let active: Locale = 'en';

const isLocale = (l: unknown): l is Locale => LOCALES.some((x) => x.code === l);
const fileFor = (l: Locale) => `../../../lang/${l.replace('-', '_')}.json`;

export async function loadLocale(l: Locale): Promise<void> {
    if (dicts[l]) return;
    const loader = loaders[fileFor(l)];
    dicts[l] = loader ? (await loader()).default : {};
}

export function setActiveLocale(l: unknown): void {
    if (!isLocale(l) || l === active) return;
    active = l;
    if (typeof document !== 'undefined') document.documentElement.lang = l;
    // If another tab switched the language, load it lazily (English is shown meanwhile, never blank).
    if (!dicts[l]) void loadLocale(l).then(() => router.reload({ only: [] }));
}

export function activeLocale(): Locale {
    return active;
}

export function intlLocale(): string {
    return LOCALES.find((x) => x.code === active)?.intl ?? 'en-US';
}

export function t(key: string, params?: Record<string, string | number | null | undefined>): string {
    let s = dicts[active]?.[key] || key;
    if (params) {
        // Longest names first so ":count" doesn't eat ":countdown".
        for (const k of Object.keys(params).sort((a, b) => b.length - a.length)) {
            s = s.split(`:${k}`).join(String(params[k] ?? ''));
        }
    }
    return s;
}

/** Call at the top of a component: keeps the active locale in sync with the server and returns t(). */
export function useT(): typeof t {
    const { locale } = usePage<{ locale?: Locale }>().props;
    setActiveLocale(locale ?? 'en');
    return t;
}

export function useLocale(): Locale {
    useT();
    return active;
}

/** Switch language: preload the dictionary, persist on the server (cookie / own account), re-render. */
/**
 * Switch language robustly (Sprint 5): the per-browser cookie is written first (so even a failed request keeps
 * the choice), the server redirects back to THIS page (no dependence on the Referer header, which some pages
 * suppress), and any failure — a dictionary chunk missing after a deploy, an expired session, a network error —
 * falls back to a full reload, which renders the page server-side in the new language.
 */
export async function switchLocale(l: Locale): Promise<void> {
    if (typeof document !== 'undefined') {
        const secure = window.location.protocol === 'https:' ? '; secure' : '';
        document.cookie = `rc_locale=${l}; path=/; max-age=31536000; samesite=lax${secure}`;
    }
    try {
        await loadLocale(l);
    } catch {
        window.location.reload();
        return;
    }
    const redirect = window.location.pathname + window.location.search;
    let confirmed = false;
    router.post(
        route('locale.update'),
        { locale: l, redirect },
        {
            preserveScroll: true,
            preserveState: true,
            // Confirmed only when the server answered with the new locale; anything else reloads the page.
            onSuccess: (page) => {
                confirmed = (page.props as { locale?: string }).locale === l;
                if (confirmed) setActiveLocale(l);
            },
            onFinish: () => {
                if (!confirmed) window.location.reload();
            },
        },
    );
}
