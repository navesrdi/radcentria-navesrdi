import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useT } from '@/lib/i18n';
import { router } from '@inertiajs/react';
import { ArrowLeft, ChevronRight, LifeBuoy, MessageCircleQuestion, Phone, Siren } from 'lucide-react';
import { useRef, useState } from 'react';

export interface HelpStatus {
    active: boolean;
    raisedAt: string | null;
    seen: boolean;
    postExamOpen: boolean;
}

/**
 * "Need help now?" (release candidate UX). One discreet, always-reachable entry that separates three different needs:
 * a question, talking to the care team, and an urgent situation right now. Only the last one raises an urgent alert,
 * and only after an explicit confirmation (no accidental activation). It works without Marie and without any AI.
 * It never promises immediate care or continuous monitoring.
 */
export function HelpButton({
    caseId,
    institution,
    contact,
    status,
}: {
    caseId: number;
    institution: string;
    contact: string | null;
    status: HelpStatus;
}) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [view, setView] = useState<'menu' | 'team' | 'urgent'>('menu');
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    // Escape (or the close button) returns focus to "Need help now?", unless the person chose a destination
    // (Marie or the questions section), which then receives focus itself.
    const trigger = useRef<HTMLButtonElement>(null);
    const handedOff = useRef(false);
    const close = () => {
        setOpen(false);
        setView('menu');
        setFailed(false);
    };
    const raise = () => {
        setBusy(true);
        setFailed(false);
        router.post(route('patient.urgent', caseId), {}, { preserveScroll: true, onError: () => setFailed(true), onFinish: () => setBusy(false) });
    };
    const toQuestions = () => {
        handedOff.current = true;
        close();
        requestAnimationFrame(() => {
            document.getElementById('sec-questions')?.setAttribute('open', '');
            document.getElementById('myq-h')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            document.getElementById('myq-body')?.focus({ preventScroll: true });
        });
    };
    const askMarie = () => {
        handedOff.current = true;
        close();
        window.dispatchEvent(new CustomEvent('rc:open-marie'));
    };
    const option =
        'flex w-full items-center gap-3 rounded-lg border p-3 text-left hover:bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

    return (
        <>
            <button
                ref={trigger}
                type="button"
                aria-haspopup="dialog"
                onClick={() => {
                    handedOff.current = false;
                    setOpen(true);
                }}
                className={`inline-flex min-h-9 items-center gap-1.5 rounded-full border px-2.5 py-1.5 text-xs font-medium whitespace-nowrap focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none sm:px-3 sm:text-sm ${
                    status.active
                        ? 'border-red-300 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100'
                        : 'border-white/40 text-white hover:bg-white/10'
                }`}
            >
                <LifeBuoy className="size-4" aria-hidden /> {t('Need help now?')}
                {status.active && <span className="sr-only"> {t('(urgent alert sent)')}</span>}
            </button>
            <Dialog open={open} onOpenChange={(v) => (v ? setOpen(true) : close())}>
                <DialogContent
                    className="max-h-[calc(100dvh-1rem)] max-w-md overflow-y-auto"
                    onCloseAutoFocus={(e) => {
                        e.preventDefault();
                        if (!handedOff.current) trigger.current?.focus();
                        handedOff.current = false;
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{t('Need help now?')}</DialogTitle>
                        <DialogDescription>
                            {t('Choose what fits best. Your care team at :institution sees what you send.', { institution })}
                        </DialogDescription>
                    </DialogHeader>

                    {(status.active || status.postExamOpen) && (
                        <p
                            role="status"
                            className="rounded-md border border-red-200 bg-red-50 p-2 text-sm text-red-950 dark:border-red-900 dark:bg-red-950 dark:text-red-100"
                        >
                            {status.active
                                ? t('Urgent alert sent:time.', { time: status.raisedAt ? ` (${formatDateTime(status.raisedAt)})` : '' })
                                : t('Your report was recorded as a task for your care team.')}{' '}
                            {status.active && status.seen && <strong>{t('A member of your care team has seen it.')} </strong>}
                            {t('This app is not monitored continuously and does not replace emergency services.')}
                        </p>
                    )}

                    {view === 'menu' && (
                        <div className="space-y-2">
                            <button type="button" className={option} onClick={() => setView('urgent')}>
                                <Siren className="size-5 shrink-0 text-red-700 dark:text-red-300" aria-hidden />
                                <span className="min-w-0 flex-1">
                                    <span className="block font-medium">{t('I feel unwell right now')}</span>
                                    <span className="text-muted-foreground block text-xs">
                                        {t('For example trouble breathing, chest pain, swelling or feeling faint.')}
                                    </span>
                                </span>
                                <ChevronRight className="text-muted-foreground size-4" aria-hidden />
                            </button>
                            <button type="button" className={option} onClick={() => setView('team')}>
                                <Phone className="text-brand-teal size-5 shrink-0 dark:text-teal-300" aria-hidden />
                                <span className="min-w-0 flex-1">
                                    <span className="block font-medium">{t('I need to talk to my care team')}</span>
                                    <span className="text-muted-foreground block text-xs">
                                        {t('Not urgent: a change, a document, or something to tell them.')}
                                    </span>
                                </span>
                                <ChevronRight className="text-muted-foreground size-4" aria-hidden />
                            </button>
                            <button type="button" className={option} onClick={askMarie}>
                                <MessageCircleQuestion className="text-brand-teal size-5 shrink-0 dark:text-teal-300" aria-hidden />
                                <span className="min-w-0 flex-1">
                                    <span className="block font-medium">{t('I have a question about my exam')}</span>
                                    <span className="text-muted-foreground block text-xs">
                                        {t('Marie explains what to expect; your care team answers anything personal.')}
                                    </span>
                                </span>
                                <ChevronRight className="text-muted-foreground size-4" aria-hidden />
                            </button>
                        </div>
                    )}

                    {view === 'team' && (
                        <div className="space-y-3 text-sm">
                            {contact && <p>{contact}</p>}
                            <p>
                                {t('You can also leave a written question for a nurse, technologist or radiologist. They answer on your case page.')}
                            </p>
                            <div className="flex flex-wrap gap-2">
                                <Button onClick={toQuestions}>{t('Write to my care team')}</Button>
                                <Button variant="ghost" onClick={() => setView('menu')}>
                                    <ArrowLeft className="size-4" aria-hidden /> {t('Back')}
                                </Button>
                            </div>
                        </div>
                    )}

                    {view === 'urgent' && (
                        <div className="space-y-3 text-sm">
                            <p className="font-semibold">
                                {t('If this may be an emergency, call your local emergency number now or tell the staff near you.')}
                            </p>
                            <p>
                                {t(
                                    'You can also send an urgent alert to your care team. Someone on the team will assess it; this is not an emergency service.',
                                )}
                            </p>
                            {failed && (
                                <p role="alert" className="font-semibold text-red-800 dark:text-red-200">
                                    {t('The alert could not be sent. Tell the staff directly or call your local emergency number.')}
                                </p>
                            )}
                            <div className="flex flex-wrap gap-2">
                                {status.active ? (
                                    <p className="text-muted-foreground text-xs">
                                        {t('An urgent alert is already open. You do not need to send another one.')}
                                    </p>
                                ) : (
                                    <Button variant="destructive" disabled={busy} onClick={raise}>
                                        <Siren className="size-4" aria-hidden /> {busy ? t('Sending…') : t('Send an urgent alert to my care team')}
                                    </Button>
                                )}
                                <Button variant="ghost" onClick={() => setView('menu')}>
                                    <ArrowLeft className="size-4" aria-hidden /> {t('Back')}
                                </Button>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
