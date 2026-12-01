import { Panel } from '@/components/rc/fields';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useEffect, useState } from 'react';

import { t } from '@/lib/i18n';
/**
 * QR landing for an authorized staff session. Opening the link never consumes the passport:
 * redemption happens only when the staff member confirms (authenticated POST).
 */
export default function PassportConfirm() {
    const { token: pathToken } = usePage<{ token: string | null }>().props;
    const [busy, setBusy] = useState(false);
    // New QR codes carry the token in the URL fragment (#t=...), never sent to the server or written to its logs.
    const [token, setToken] = useState<string | null>(pathToken);
    useEffect(() => {
        if (pathToken) return;
        const m = window.location.hash.match(/(?:^#|&)t=([A-Za-z0-9_-]{20,100})/);
        if (m) {
            setToken(m[1]);
            window.history.replaceState(null, '', window.location.pathname); // drop it from the address bar and history
        }
    }, [pathToken]);

    return (
        <AppLayout breadcrumbs={[{ title: t('Imaging Passport'), href: '/passport/scan' }]}>
            <Head title={t('Imaging Passport')}>
                <meta name="referrer" content="no-referrer" />
            </Head>
            <div className="max-w-xl p-4 lg:p-6">
                <Panel title={t('Open this Imaging Passport?')} id="passport-confirm-h">
                    <p className="text-sm">
                        {t(
                            'Opening the passport uses it once and shows the latest version of the case, if you are authorized for it at your institution.',
                        )}
                    </p>
                    <div className="mt-4 flex flex-wrap gap-2">
                        {!token && (
                            <p role="alert" className="w-full text-sm">
                                {t('No passport code was found in this link. Use "Scan Imaging Passport" and type the code instead.')}
                            </p>
                        )}
                        <Button
                            disabled={busy || !token}
                            onClick={() => {
                                setBusy(true);
                                router.post(route('passport.redeem'), { token }, { onFinish: () => setBusy(false) });
                            }}
                        >
                            <KeyRound className="size-4" aria-hidden /> {busy ? t('Opening…') : t('Open passport')}
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={route('worklist')}>{t('Cancel')}</Link>
                        </Button>
                    </div>
                </Panel>
            </div>
        </AppLayout>
    );
}
