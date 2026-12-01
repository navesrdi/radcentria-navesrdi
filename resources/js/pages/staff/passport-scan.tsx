import { Panel } from '@/components/rc/fields';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Camera, CameraOff, KeyRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { t } from '@/lib/i18n';
import { tokenFromScan } from '@/lib/passport-token';
interface Handoff {
    status: 'active' | 'none' | 'redeemed' | 'expired';
    caseId: number;
    reference: string;
    patient: string;
}

/**
 * Judge demo (P0): import the Imaging Passport of YOUR sandbox patient in one click — no camera, second device or
 * copied code. The server validates everything (demo mode, sandbox nurse, sandbox case, expiry, single use).
 */
function HandoffCard({ handoff }: { handoff: Handoff }) {
    const [busy, setBusy] = useState(false);
    return (
        <section aria-labelledby="handoff-h" className="border-brand-teal rounded-xl border-2 p-4 md:col-span-2">
            <h2 id="handoff-h" className="text-base font-semibold">
                {t('Guided demo: your sandbox patient')}
            </h2>
            <p className="mt-1 text-sm">
                {handoff.patient} · {handoff.reference}
            </p>
            {handoff.status === 'active' && (
                <>
                    <p className="text-muted-foreground mt-1 text-sm">
                        {t(
                            'The patient submitted the pre-screening and holds a valid Imaging Passport. Import it to start the nursing review (it can be used only once).',
                        )}
                    </p>
                    <Button
                        className="mt-3 min-h-11"
                        disabled={busy}
                        onClick={() => {
                            setBusy(true);
                            router.post(route('passport.handoff'), {}, { onFinish: () => setBusy(false) });
                        }}
                    >
                        <KeyRound className="size-4" aria-hidden /> {busy ? t('Importing…') : t("Import patient's Imaging Passport")}
                    </Button>
                </>
            )}
            {handoff.status === 'none' && (
                <p className="mt-1 text-sm">
                    {t(
                        'No Imaging Passport yet: the patient issues it by submitting the pre-screening. Use the Judge Guide to switch back to the patient.',
                    )}
                </p>
            )}
            {handoff.status === 'redeemed' && (
                <p className="mt-1 text-sm">
                    {t('This passport was already used.')}{' '}
                    <Link href={route('cases.show', handoff.caseId)} className="underline">
                        {t('Open the case')}
                    </Link>
                </p>
            )}
            {handoff.status === 'expired' && (
                <p className="mt-1 text-sm">{t('This passport expired or was replaced. The patient can issue a new one from the portal.')}</p>
            )}
            <p className="text-muted-foreground mt-2 text-xs">{t('Scanning the QR or typing the code below still works.')}</p>
        </section>
    );
}

export default function PassportScan() {
    const { handoff } = usePage<{ handoff: Handoff | null }>().props;
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState(false);
    const [scanning, setScanning] = useState(false);
    const [camError, setCamError] = useState<string | null>(null);
    const videoRef = useRef<HTMLVideoElement>(null);
    const controlsRef = useRef<{ stop: () => void } | null>(null);

    const redeem = (data: { code?: string; token?: string }) => {
        setBusy(true);
        router.post(route('passport.redeem'), data, { onFinish: () => setBusy(false) });
    };

    const stop = () => {
        controlsRef.current?.stop();
        controlsRef.current = null;
        setScanning(false);
    };

    const start = async () => {
        setCamError(null);
        if (!window.isSecureContext) {
            setCamError(t('Camera scanning needs HTTPS. Use the manual code below.'));
            return;
        }
        try {
            const { BrowserQRCodeReader } = await import('@zxing/browser');
            const reader = new BrowserQRCodeReader();
            setScanning(true);
            controlsRef.current = await reader.decodeFromVideoDevice(undefined, videoRef.current!, (result) => {
                if (!result) return;
                const token = tokenFromScan(result.getText(), window.location.origin);
                stop();
                if (token) redeem({ token });
                else setCamError(t('That QR code is not a RadCentria Imaging Passport for this site.'));
            });
        } catch {
            setScanning(false);
            setCamError(t('Could not access the camera. Check permissions, or use the manual code.'));
        }
    };

    useEffect(() => () => controlsRef.current?.stop(), []);

    return (
        <AppLayout breadcrumbs={[{ title: t('Scan Imaging Passport'), href: '/passport/scan' }]}>
            <Head title={t('Scan Imaging Passport')} />
            <div className="grid max-w-4xl gap-4 p-4 md:grid-cols-2 lg:p-6">
                {handoff && <HandoffCard handoff={handoff} />}
                <Panel title={t('Scan with camera')} id="cam-h">
                    <div className="relative aspect-square overflow-hidden rounded-lg bg-neutral-900">
                        <video ref={videoRef} className="size-full object-cover" muted playsInline aria-label={t('Camera preview')} />
                        {!scanning && (
                            <div className="absolute inset-0 flex items-center justify-center text-sm text-white/70">{t('Camera off')}</div>
                        )}
                    </div>
                    <div className="mt-3 flex gap-2">
                        {!scanning ? (
                            <Button onClick={start} disabled={busy}>
                                <Camera className="size-4" /> {t('Start camera')}
                            </Button>
                        ) : (
                            <Button variant="outline" onClick={stop}>
                                <CameraOff className="size-4" /> {t('Stop')}
                            </Button>
                        )}
                    </div>
                    {camError && (
                        <p role="alert" className="mt-2 text-sm text-red-700">
                            {camError}
                        </p>
                    )}
                </Panel>
                <Panel title={t('Manual code (fallback)')} id="manual-h">
                    <form
                        className="space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (code.trim()) redeem({ code });
                        }}
                    >
                        <label htmlFor="code" className="block text-sm font-medium">
                            {t('Passport code shown under the QR')}
                        </label>
                        <Input
                            id="code"
                            value={code}
                            onChange={(e) => setCode(e.target.value)}
                            placeholder={t('RC-XXXXX-XXXXX')}
                            autoComplete="off"
                            className="font-mono uppercase"
                        />
                        <Button type="submit" disabled={busy || !code.trim()}>
                            <KeyRound className="size-4" /> {t('Redeem')}
                        </Button>
                    </form>
                    <p className="text-muted-foreground mt-3 text-xs">
                        {t(
                            'Passports are single-use, expire, and only open cases you are authorized for at your institution. The passport alone never grants access.',
                        )}
                    </p>
                </Panel>
            </div>
        </AppLayout>
    );
}
