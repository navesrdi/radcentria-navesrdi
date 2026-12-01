import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { useT } from '@/lib/i18n';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight, Home, ShieldAlert } from 'lucide-react';

/**
 * Access denied, with a way out (P0 for judges). Typical cause in the demo: the role was switched in another tab or
 * before pressing Back, so this browser is now signed in as a different role. Nothing of the forbidden page is shown.
 */
export default function Forbidden() {
    const t = useT();
    const { message, role, isDemo } = usePage<{ message: string; role: string; isDemo: boolean }>().props;
    return (
        <div className="bg-background min-h-screen">
            <Head title={t('No access to this page')} />
            <DemoBanner />
            <main id="main" className="mx-auto flex max-w-lg flex-col items-center px-4 py-16 text-center">
                <AppLogoIcon className="text-brand-teal size-10" />
                <ShieldAlert className="mt-6 size-10 text-amber-600" aria-hidden />
                <h1 className="mt-3 text-2xl font-semibold">{t('No access to this page')}</h1>
                <p className="mt-3">{message}</p>
                {isDemo && (
                    <p className="text-muted-foreground mt-2 text-sm">
                        {t(
                            'Tip: in the demo, a role switch changes the whole browser. Use the judge guide or the demo home to switch roles; the same private sandbox case comes with you.',
                        )}
                    </p>
                )}
                <div className="mt-6 flex flex-wrap justify-center gap-2">
                    <Link
                        href={route('dashboard')}
                        className="bg-brand-navy inline-flex min-h-11 items-center gap-1.5 rounded-md px-4 text-sm font-semibold text-white"
                    >
                        <ArrowRight className="size-4" aria-hidden /> {t('Go to my current view (:role)', { role })}
                    </Link>
                    <Link href="/" className="inline-flex min-h-11 items-center gap-1.5 rounded-md border px-4 text-sm font-semibold">
                        <Home className="size-4" aria-hidden /> {t('Demo home: switch roles')}
                    </Link>
                </div>
            </main>
        </div>
    );
}
