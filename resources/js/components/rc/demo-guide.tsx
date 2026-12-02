import { switchDemoRole } from '@/lib/demo-switch';
import { useT } from '@/lib/i18n';
import { usePage } from '@inertiajs/react';
import { Check, ChevronDown, Compass, ExternalLink, FlaskConical, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface GuideStep {
    key: string;
    title: string;
    detail: string;
    done?: boolean;
    role: string | null;
    roleLabel: string | null;
    userId: number | null;
    path: string | null;
}

interface Guide {
    alert?: (GuideStep & { title: string; detail: string }) | null;
    institution: { id: number; name: string; presetLabel: string };
    otherInstitution: { id: number; name: string; presetLabel: string } | null;
    caseId: number | null;
    caseState: string | null;
    steps: GuideStep[];
    current: number | null;
    completion?: string | null;
    extras: GuideStep[];
}

/** Floating guided-demo panel for judges: follows the visitor's own sandbox case with one-click deep links. */
export function DemoGuide({ side = 'left' }: { side?: 'left' | 'right' }) {
    const { demoGuide: guide, auth } = usePage<{ demoGuide: Guide | null; auth: { user: { roleLabel: string; name: string } | null } }>().props;
    const t = useT();
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    // Compact by default: the current step and its one action. The full list is one click away.
    const [expanded, setExpandedState] = useState(false);
    useEffect(() => setExpandedState(localStorage.getItem('demo-guide-expanded') === 'true'), []);
    const setExpanded = (v: boolean) => {
        localStorage.setItem('demo-guide-expanded', String(v));
        setExpandedState(v);
    };

    useEffect(() => {
        const stored = localStorage.getItem('demo-guide-open');
        setOpen(stored === null ? window.innerWidth >= 1024 : stored === 'true');
    }, []);
    const toggleButton = useRef<HTMLButtonElement>(null);
    const returnFocus = useRef(false);
    const toggle = (v: boolean) => {
        setOpen(v);
        localStorage.setItem('demo-guide-open', String(v));
        returnFocus.current = !v;
    };
    // Escape closes the guide only when it is the topmost layer: an open dialog or Marie's panel closes first
    // (they mark the event handled). Focus goes back to the button that reopens the guide.
    useEffect(() => {
        if (!open) {
            if (returnFocus.current) toggleButton.current?.focus();
            returnFocus.current = false;
            return;
        }
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== 'Escape' || e.defaultPrevented) return;
            if (document.body.classList.contains('marie-open')) return;
            if (document.querySelector('[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]')) return;
            toggle(false);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [open]);

    // The page makes room for the open guide (see app.css): a column on wide screens, a bottom sheet otherwise.
    const panel = useRef<HTMLElement>(null);
    useEffect(() => {
        const body = document.body;
        if (!guide || !open) {
            body.classList.remove('guide-open');
            return;
        }
        body.classList.add('guide-open');
        body.classList.toggle('guide-right', side === 'right');
        body.classList.toggle('guide-compact', !expanded);
        const el = panel.current;
        const ro = el ? new ResizeObserver(() => document.documentElement.style.setProperty('--rc-guide-h', `${el.offsetHeight}px`)) : null;
        if (el && ro) ro.observe(el);
        return () => {
            ro?.disconnect();
            body.classList.remove('guide-open', 'guide-right', 'guide-compact');
        };
    }, [open, guide, side, expanded]);

    if (!guide) return null;

    const startSandbox = (institutionId: number) => {
        setBusy(true);
        switchDemoRole(route('demo.sandbox'), { institution_id: institutionId }, () => setBusy(false));
    };
    const go = (s: GuideStep) => {
        if (s.key === 'sandbox') {
            if (!guide.caseId) startSandbox(guide.institution.id);
            return;
        }
        if (!s.userId) return;
        setBusy(true);
        switchDemoRole(route('demo.enter', s.userId), { case_id: guide.caseId, redirect: s.path }, () => setBusy(false));
    };

    if (!open) {
        return (
            <button
                ref={toggleButton}
                type="button"
                data-rc-guide="toggle"
                onClick={() => toggle(true)}
                className="bg-brand-navy fixed bottom-4 left-4 z-50 flex items-center gap-2 rounded-full px-4 py-2.5 text-sm font-semibold text-white shadow-lg hover:opacity-90 focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:outline-none"
            >
                <Compass className="size-4 text-teal-300" aria-hidden /> {t('Judge guide')}
            </button>
        );
    }

    if (!expanded) {
        const cur = guide.current !== null ? guide.steps[guide.current] : null;
        const target = guide.alert ? { ...guide.alert, key: 'alert', path: null, done: false } : cur;
        const canGo = target ? (target.key === 'sandbox' ? !guide.caseId : !!target.userId && !!guide.caseId) : false;
        return (
            <aside
                ref={panel}
                aria-label={t('Guided demo')}
                data-rc-guide="compact"
                className={`bg-card fixed bottom-3 z-50 w-[min(94vw,22rem)] rounded-xl border text-sm shadow-xl ${side === 'right' ? 'right-3' : 'left-3'}`}
            >
                <div className="flex items-center justify-between gap-2 px-3 pt-2.5">
                    <p className="flex items-center gap-1.5 text-xs font-semibold">
                        <Compass className="text-brand-teal size-4 dark:text-teal-300" aria-hidden /> {t('Judge guide')}
                        {guide.caseId && guide.current !== null && (
                            <span className="text-muted-foreground font-normal">
                                · {t('Step :n of :total', { n: guide.current + 1, total: guide.steps.length })}
                            </span>
                        )}
                    </p>
                    <span className="flex items-center gap-1">
                        <button type="button" onClick={() => setExpanded(true)} className="text-brand-teal text-xs underline dark:text-teal-300">
                            {t('All steps')}
                        </button>
                        <button
                            type="button"
                            onClick={() => toggle(false)}
                            aria-label={t('Minimize guide (Escape)')}
                            className="hover:bg-muted rounded p-0.5 focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:outline-none"
                        >
                            <ChevronDown className="size-4" />
                        </button>
                    </span>
                </div>
                <div className="px-3 pt-1 pb-3">
                    {target ? (
                        <>
                            <p className={`leading-snug font-medium ${guide.alert ? 'text-red-800 dark:text-red-200' : ''}`}>{target.title}</p>
                            <p className="text-muted-foreground mt-0.5 line-clamp-2 text-xs">{target.detail}</p>
                            {canGo && (
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => go(target)}
                                    className={`mt-2 inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-semibold text-white disabled:opacity-60 ${guide.alert ? 'bg-red-700' : 'bg-brand-teal'}`}
                                >
                                    {target.key === 'sandbox' ? t('Start sandbox') : t('Open as :role', { role: target.roleLabel ?? '' })}
                                </button>
                            )}
                        </>
                    ) : (
                        <p role="status" className="text-xs">
                            {guide.completion ?? t('Journey complete. Try another scenario on the home page.')}
                        </p>
                    )}
                </div>
            </aside>
        );
    }

    return (
        <aside
            ref={panel}
            aria-label={t('Guided demo')}
            data-rc-guide="sheet"
            className={
                side === 'right'
                    ? 'bg-card fixed inset-x-0 bottom-0 z-50 flex max-h-[45vh] flex-col overflow-hidden rounded-t-xl border text-sm shadow-2xl min-[1600px]:inset-x-auto min-[1600px]:top-[4.5rem] min-[1600px]:right-4 min-[1600px]:bottom-4 min-[1600px]:max-h-none min-[1600px]:w-[22rem] min-[1600px]:rounded-xl'
                    : 'bg-card fixed inset-x-0 bottom-0 z-50 flex max-h-[45vh] flex-col overflow-hidden rounded-t-xl border text-sm shadow-2xl xl:inset-x-auto xl:top-[4.5rem] xl:bottom-4 xl:left-4 xl:max-h-none xl:w-[22rem] xl:rounded-xl'
            }
        >
            <div className="bg-brand-navy flex items-center justify-between px-3 py-2 text-white">
                <p className="flex items-center gap-1.5 font-semibold">
                    <Compass className="size-4 text-teal-300" aria-hidden /> {t('Judge guide')}
                </p>
                <span className="flex items-center gap-2">
                    <button type="button" onClick={() => setExpanded(false)} className="text-xs underline opacity-90 hover:opacity-100">
                        {t('Compact')}
                    </button>
                    <button
                        type="button"
                        onClick={() => toggle(false)}
                        aria-label={t('Minimize guide (Escape)')}
                        className="rounded opacity-80 hover:opacity-100 focus-visible:ring-2 focus-visible:ring-teal-400 focus-visible:outline-none"
                    >
                        <ChevronDown className="size-4" />
                    </button>
                </span>
            </div>
            <div className="overflow-auto p-3">
                <p className="text-muted-foreground text-xs">
                    {guide.institution.name} · {guide.institution.presetLabel}
                    {guide.caseId ? (
                        <>
                            {' '}
                            · {t('your case #:id', { id: guide.caseId })}: <span className="text-foreground font-medium">{guide.caseState}</span>
                        </>
                    ) : (
                        <> · {t('no sandbox yet: the shared team works on seeded example cases')}</>
                    )}
                </p>
                <p className="mt-1 text-xs">
                    {t('Follow one synthetic patient through every role. The guide never advances clinical steps for you.')}
                </p>
                {guide.caseId && guide.current !== null && (
                    <p className="mt-1 text-xs font-semibold">{t('Step :n of :total', { n: guide.current + 1, total: guide.steps.length })}</p>
                )}
                {auth.user && (
                    <p className="mt-1 text-xs">
                        {t('You are now:')} <span className="font-semibold">{auth.user.roleLabel}</span> · {auth.user.name}
                    </p>
                )}
                <p className="mt-1 flex flex-wrap gap-3 text-xs">
                    <a href="/" className="text-brand-teal underline dark:text-teal-300">
                        {t('Demo home')}
                    </a>
                    <a href="/dashboard" className="text-brand-teal underline dark:text-teal-300">
                        {t('Something went wrong? Go to my current view')}
                    </a>
                </p>
                {guide.alert && (
                    <div
                        role="status"
                        className="mt-2 rounded-md border-2 border-red-600 bg-red-50 p-2 text-xs text-red-950 dark:bg-red-950 dark:text-red-50"
                    >
                        <p className="font-semibold">{guide.alert.title}</p>
                        <p className="mt-0.5">{guide.alert.detail}</p>
                        {guide.alert.userId && (
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => go({ ...guide.alert!, key: 'alert', path: null })}
                                className="mt-1.5 rounded-md bg-red-700 px-2.5 py-1 font-semibold text-white hover:bg-red-800 disabled:opacity-60"
                            >
                                {t('Open as :role', { role: guide.alert.roleLabel ?? '' })}
                            </button>
                        )}
                    </div>
                )}
                <ol className="mt-2 space-y-2">
                    {guide.steps.map((s, i) => {
                        const isCurrent = guide.current === i;
                        const canGo = s.key === 'sandbox' ? !guide.caseId : !!s.userId && !!guide.caseId;
                        return (
                            <li
                                key={s.key}
                                aria-current={isCurrent ? 'step' : undefined}
                                className={`rounded-lg border p-2 ${isCurrent ? 'border-teal-500 bg-teal-50/70 dark:bg-teal-950/40' : ''}`}
                            >
                                <div className="flex items-start gap-2">
                                    <span
                                        className={`mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full text-[11px] font-bold ${
                                            s.done
                                                ? 'bg-brand-teal text-white'
                                                : isCurrent
                                                  ? 'border-brand-teal text-brand-teal border-2'
                                                  : 'text-muted-foreground border'
                                        }`}
                                    >
                                        {s.done ? <Check className="size-3" aria-hidden /> : i + 1}
                                        <span className="sr-only">{s.done ? t('done') : isCurrent ? t('current step') : t('upcoming')}</span>
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className={`leading-snug font-medium ${s.done ? 'text-muted-foreground' : ''}`}>{s.title}</p>
                                        {isCurrent && <p className="text-muted-foreground mt-0.5 text-xs">{s.detail}</p>}
                                        {isCurrent && canGo && (
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => go(s)}
                                                className="bg-brand-teal mt-1.5 inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-semibold text-white disabled:opacity-60"
                                            >
                                                {s.key === 'sandbox' ? (
                                                    <>
                                                        <FlaskConical className="size-3.5" aria-hidden /> {t('Start sandbox')}
                                                    </>
                                                ) : (
                                                    <>{t('Open as :role', { role: s.roleLabel ?? '' })}</>
                                                )}
                                            </button>
                                        )}
                                    </div>
                                </div>
                            </li>
                        );
                    })}
                </ol>
                {guide.current === null && guide.caseId && (
                    <p role="status" className="mt-2 rounded-md bg-teal-50 p-2 text-xs text-teal-900 dark:bg-teal-950 dark:text-teal-100">
                        {guide.completion ?? t('Journey complete. Try another scenario on the home page.')}
                    </p>
                )}

                <p className="text-muted-foreground mt-3 text-xs font-semibold tracking-wide uppercase">{t('Also try')}</p>
                <ul className="mt-1 space-y-1">
                    {guide.extras.map((x) => (
                        <li key={x.key}>
                            <button
                                type="button"
                                disabled={busy || !x.userId}
                                onClick={() => go(x)}
                                className="flex w-full items-start gap-1.5 rounded px-1 py-1 text-left text-xs hover:bg-neutral-50 disabled:opacity-50 dark:hover:bg-neutral-800"
                            >
                                <ExternalLink className="text-brand-teal mt-0.5 size-3.5 shrink-0" aria-hidden />
                                <span>
                                    <span className="font-medium">{x.title}</span> <span className="text-muted-foreground">— {x.detail}</span>
                                </span>
                            </button>
                        </li>
                    ))}
                    {guide.otherInstitution && (
                        <li>
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => startSandbox(guide.otherInstitution!.id)}
                                className="flex w-full items-start gap-1.5 rounded px-1 py-1 text-left text-xs hover:bg-neutral-50 disabled:opacity-50 dark:hover:bg-neutral-800"
                            >
                                <FlaskConical className="text-brand-teal mt-0.5 size-3.5 shrink-0" aria-hidden />
                                <span>
                                    <span className="font-medium">
                                        {t('New sandbox at :institution', { institution: guide.otherInstitution.name })}
                                    </span>{' '}
                                    <span className="text-muted-foreground">— {guide.otherInstitution.presetLabel}</span>
                                </span>
                            </button>
                        </li>
                    )}
                </ul>
                <button
                    type="button"
                    onClick={() => toggle(false)}
                    className="text-muted-foreground mt-3 flex items-center gap-1 text-xs hover:underline"
                >
                    <X className="size-3" aria-hidden /> {t('Hide guide')}
                </button>
            </div>
        </aside>
    );
}
