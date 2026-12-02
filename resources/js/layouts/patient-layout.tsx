import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { DemoGuide } from '@/components/rc/demo-guide';
import { FlashMessages } from '@/components/rc/flash';
import { AccessibilityButton, LanguageSelect } from '@/components/rc/preferences';
import { useT } from '@/lib/i18n';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { LogOut } from 'lucide-react';
import { useEffect, useRef } from 'react';

/** Mobile-first patient layout: one column, plain language, one obvious next step. */
export default function PatientLayout({ children, headerAction }: { children: React.ReactNode; headerAction?: React.ReactNode }) {
    const { name } = usePage<SharedData>().props;
    const t = useT();
    // The sticky header's real height (it wraps with large text on small screens) keeps focused controls clear of it.
    const header = useRef<HTMLElement>(null);
    useEffect(() => {
        const el = header.current;
        if (!el || typeof ResizeObserver === 'undefined') return;
        // Where the header ends on screen: Marie's phone sheet stops there, so "Need help now?" is never covered.
        const bottom = () => document.documentElement.style.setProperty('--rc-header-bottom', `${Math.max(0, el.getBoundingClientRect().bottom)}px`);
        const ro = new ResizeObserver(() => {
            document.documentElement.style.setProperty('--rc-header-h', `${el.offsetHeight}px`);
            bottom();
        });
        ro.observe(el);
        window.addEventListener('scroll', bottom, { passive: true });
        window.addEventListener('resize', bottom);
        bottom();
        return () => {
            ro.disconnect();
            window.removeEventListener('scroll', bottom);
            window.removeEventListener('resize', bottom);
        };
    }, []);
    return (
        <div className="bg-background min-h-screen">
            <DemoBanner />
            {/* Sticky: the "Need help now?" entry stays reachable while scrolling, also with Marie closed. */}
            <header ref={header} className="rc-patient-header bg-brand-navy sticky top-0 z-30 text-white">
                <div className="mx-auto flex max-w-xl flex-wrap items-center justify-between gap-2 px-4 py-2.5">
                    <Link href="/my" className="flex items-center gap-2 font-semibold">
                        <AppLogoIcon className="size-6 text-teal-300" />
                        <span className="hidden sm:inline">{name}</span>
                    </Link>
                    <div className="flex min-w-0 flex-wrap items-center justify-end gap-1.5 text-sm">
                        {headerAction}
                        <LanguageSelect tone="onDark" />
                        <AccessibilityButton tone="onDark" compact />
                        <Link href={route('logout')} method="post" as="button" className="flex items-center gap-1 text-white/80 hover:text-white">
                            <LogOut className="size-4" aria-hidden /> <span className="sr-only">{t('Sign out')}</span>
                        </Link>
                    </div>
                </div>
            </header>
            <main id="main" className="mx-auto max-w-xl space-y-4 px-4 py-4">
                <FlashMessages />
                {children}
            </main>
            <DemoGuide />
        </div>
    );
}
