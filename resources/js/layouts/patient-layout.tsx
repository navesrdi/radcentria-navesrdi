import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { DemoGuide } from '@/components/rc/demo-guide';
import { FlashMessages } from '@/components/rc/flash';
import { AccessibilityButton, LanguageSelect } from '@/components/rc/preferences';
import { useT } from '@/lib/i18n';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { LogOut } from 'lucide-react';

/** Mobile-first patient layout: one column, plain language, one obvious next step. */
export default function PatientLayout({ children }: { children: React.ReactNode }) {
    const { auth, name } = usePage<SharedData>().props;
    const t = useT();
    return (
        <div className="bg-background min-h-screen">
            <DemoBanner />
            <header className="bg-brand-navy text-white">
                <div className="mx-auto flex max-w-xl items-center justify-between px-4 py-3">
                    <Link href="/my" className="flex items-center gap-2 font-semibold">
                        <AppLogoIcon className="size-6 text-teal-300" />
                        {name}
                    </Link>
                    <div className="flex flex-wrap items-center justify-end gap-2 text-sm">
                        <span className="hidden text-white/80 md:inline">{auth.user?.name}</span>
                        <LanguageSelect tone="onDark" />
                        <AccessibilityButton tone="onDark" compact />
                        <Link href={route('logout')} method="post" as="button" className="flex items-center gap-1 text-white/80 hover:text-white">
                            <LogOut className="size-4" aria-hidden /> {t('Sign out')}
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
