import '../css/app.css';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { route as routeFn } from 'ziggy-js';
import { initializeTheme } from './hooks/use-appearance';
import { loadLocale, setActiveLocale, type Locale } from './lib/i18n';

declare global {
    const route: typeof routeFn;
}

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) => resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob('./pages/**/*.tsx')),
    setup({ el, App, props }) {
        const root = createRoot(el);
        // Load the visitor's dictionary before the first render, so the page never flashes in another language.
        const locale = ((props.initialPage.props as { locale?: Locale }).locale ?? 'en') as Locale;
        loadLocale(locale)
            .catch(() => undefined)
            .finally(() => {
                setActiveLocale(locale);
                root.render(<App {...props} />);
            });
    },
    // The built-in progress bar uses an invalid ARIA role ("bar") that it also depends on internally, so it is
    // disabled; buttons and Marie show their own accessible busy states.
    progress: false,
});

// Theme, text size, contrast and motion (already applied inline before paint; this keeps them in sync).
initializeTheme();
