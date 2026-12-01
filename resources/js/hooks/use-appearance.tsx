import { useSyncExternalStore } from 'react';

/**
 * Accessibility & appearance preferences. Stored per browser (localStorage), never on the account or the
 * server, so they never affect other users and never touch clinical data, permissions or workflow.
 * The same logic runs inline in app.blade.php before the first paint (no theme flash).
 */
export type Appearance = 'light' | 'dark' | 'system';
export type TextSize = 'standard' | 'large' | 'xlarge';

export interface Preferences {
    theme: Appearance;
    textSize: TextSize;
    highContrast: boolean;
    reduceMotion: boolean;
}

export const DEFAULT_PREFERENCES: Preferences = { theme: 'system', textSize: 'standard', highContrast: false, reduceMotion: false };

const KEY = 'rc-prefs';
const listeners = new Set<() => void>();
let cache: Preferences | null = null;

const prefersDark = () => typeof window !== 'undefined' && window.matchMedia('(prefers-color-scheme: dark)').matches;

function read(): Preferences {
    if (cache) return cache;
    let stored: Partial<Preferences> = {};
    try {
        stored = JSON.parse(localStorage.getItem(KEY) || '{}');
    } catch {
        stored = {};
    }
    // Backwards compatibility with the starter kit's "appearance" key.
    const legacy = localStorage.getItem('appearance') as Appearance | null;
    cache = { ...DEFAULT_PREFERENCES, ...(legacy ? { theme: legacy } : {}), ...stored };
    return cache;
}

export function applyPreferences(p: Preferences) {
    const root = document.documentElement;
    root.classList.toggle('dark', p.theme === 'dark' || (p.theme === 'system' && prefersDark()));
    root.classList.toggle('high-contrast', p.highContrast);
    root.classList.toggle('reduce-motion', p.reduceMotion);
    root.dataset.textSize = p.textSize;
    root.style.colorScheme = root.classList.contains('dark') ? 'dark' : 'light';
}

export function setPreferences(patch: Partial<Preferences>) {
    cache = { ...read(), ...patch };
    localStorage.setItem(KEY, JSON.stringify(cache));
    localStorage.setItem('appearance', cache.theme);
    applyPreferences(cache);
    listeners.forEach((l) => l());
}

export function resetPreferences() {
    setPreferences({ ...DEFAULT_PREFERENCES });
}

export function initializeTheme() {
    applyPreferences(read());
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => applyPreferences(read()));
    // Another tab changed a preference: follow it.
    window.addEventListener('storage', (e) => {
        if (e.key === KEY) {
            cache = null;
            applyPreferences(read());
            listeners.forEach((l) => l());
        }
    });
}

const subscribe = (l: () => void) => {
    listeners.add(l);
    return () => listeners.delete(l);
};

export function usePreferences(): Preferences {
    return useSyncExternalStore(subscribe, read, () => DEFAULT_PREFERENCES);
}

/** Starter-kit compatible API (settings/appearance and the appearance toggles). */
export function useAppearance() {
    const prefs = usePreferences();
    return { appearance: prefs.theme, updateAppearance: (theme: Appearance) => setPreferences({ theme }) };
}
