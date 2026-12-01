import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { Head, Link, usePage } from '@inertiajs/react';
import { Lock } from 'lucide-react';

import { t } from '@/lib/i18n';
/** QR landing without an authorized staff session: reveals nothing about the case or the token's validity. */
export default function PassportSignin() {
    const { signedInAsPatient } = usePage<{ signedInAsPatient: boolean }>().props;
    return (
        <>
            <Head title={t('Imaging Passport')}>
                <meta name="referrer" content="no-referrer" />
            </Head>
            <DemoBanner />
            <div className="bg-background flex min-h-[80vh] items-center justify-center p-6">
                <div className="bg-card max-w-sm rounded-xl border p-6 text-center">
                    <AppLogoIcon className="text-brand-teal mx-auto size-10" />
                    <h1 className="mt-3 text-lg font-semibold">{t('Imaging Passport')}</h1>
                    <p className="text-muted-foreground mt-2 flex items-start gap-2 text-left text-sm">
                        <Lock className="mt-0.5 size-4 shrink-0" aria-hidden />
                        {signedInAsPatient
                            ? t(
                                  'This code is for the imaging staff. Please show it at the front desk — it does not open anything on your own device.',
                              )
                            : t(
                                  'Staff: sign in on an authorized workstation and scan again. The passport alone never grants access to any information.',
                              )}
                    </p>
                    {!signedInAsPatient && (
                        <Link href="/" className="bg-brand-navy mt-4 inline-block rounded-md px-4 py-2 text-sm font-medium text-white">
                            {t('Go to sign-in')}
                        </Link>
                    )}
                </div>
            </div>
        </>
    );
}
