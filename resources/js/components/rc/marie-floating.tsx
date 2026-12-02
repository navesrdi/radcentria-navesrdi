import { MarieAvatar, MarieHeader } from '@/components/rc/marie';
import { MarieChat } from '@/components/rc/marie-chat';
import { useT } from '@/lib/i18n';
import { type ChatMessage } from '@/types/case';
import { Minus } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ComponentProps, type ReactNode } from 'react';

/**
 * Floating Marie (Sprint 5). Closed by default; opens only on an explicit click. Desktop: a non-modal side panel
 * (the page reserves room for it, so it never covers fields, buttons or alerts). Phone: a bottom sheet the person
 * opened on purpose and can minimize at any time. The chat stays mounted while minimized, so the conversation,
 * an unsent draft and the questionnaire (saved server-side) are all preserved. Escape minimizes and focus returns
 * to the launcher. No automatic messages, no attention-grabbing animation (motion only when allowed).
 */
export function MarieFloating({
    caseId,
    context,
    extraTop,
    ...chat
}: {
    caseId: number;
    context: ComponentProps<typeof MarieHeader>['context'];
    extraTop?: ReactNode;
    channel: string;
    messages: ChatMessage[];
    audience: 'patient' | 'professional';
    renderAnswer: (m: ChatMessage) => ReactNode;
    suggestions?: string[];
    placeholder: string;
    emptyText?: string;
    onDone: () => void;
}) {
    const t = useT();
    const panelId = useId();
    const titleId = useId();
    const storageKey = `rc-marie-open-${caseId}`;
    const [open, setOpen] = useState(false);
    const launcher = useRef<HTMLButtonElement>(null);
    const title = useRef<HTMLHeadingElement>(null);

    // Restore an explicitly opened panel after a reload (language or theme change), never open it by itself.
    useEffect(() => {
        if (sessionStorage.getItem(storageKey) === '1') setOpen(true);
    }, [storageKey]);

    useEffect(() => {
        sessionStorage.setItem(storageKey, open ? '1' : '0');
        document.body.classList.toggle('marie-open', open);
        return () => document.body.classList.remove('marie-open');
    }, [open, storageKey]);

    const show = () => {
        setOpen(true);
        requestAnimationFrame(() => title.current?.focus());
    };
    // Other entries (e.g. "Need help now?" → "I have a question") can open Marie without duplicating her.
    useEffect(() => {
        const onOpen = () => show();
        window.addEventListener('rc:open-marie', onOpen);
        return () => window.removeEventListener('rc:open-marie', onOpen);
    }, []);
    const hide = () => {
        setOpen(false);
        requestAnimationFrame(() => launcher.current?.focus());
    };
    // Escape closes only the topmost layer: a modal dialog above Marie closes first (Radix marks the event handled);
    // otherwise Marie minimizes (and marks it handled, so the judge guide below stays open) and focus returns to
    // the launcher that opened her.
    useEffect(() => {
        if (!open) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== 'Escape' || e.defaultPrevented) return;
            if (document.querySelector('[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]')) return;
            e.preventDefault();
            hide();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [open]);

    return (
        <>
            {!open && (
                <button
                    ref={launcher}
                    type="button"
                    onClick={show}
                    aria-expanded={false}
                    aria-controls={panelId}
                    className="marie-launcher bg-card focus-visible:ring-ring fixed right-4 bottom-4 z-40 flex items-center gap-2 rounded-full border p-1.5 shadow-lg focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none sm:pr-3"
                >
                    <MarieAvatar size={40} />
                    {/* Avatar only on small screens (no overlap with other floating controls); the accessible name stays. */}
                    <span className="sr-only sm:not-sr-only sm:text-sm sm:font-semibold">{t('Ask Marie')}</span>
                    <span className="sr-only">{t('Opens the assistant panel. Marie is software and cannot clear you for the exam.')}</span>
                </button>
            )}
            <aside
                id={panelId}
                role="dialog"
                aria-modal="false"
                aria-labelledby={titleId}
                hidden={!open}
                className="marie-panel bg-card fixed inset-x-0 bottom-0 z-40 flex h-[78vh] flex-col rounded-t-2xl border-t shadow-2xl lg:inset-x-auto lg:top-0 lg:right-0 lg:h-auto lg:w-[26rem] lg:rounded-none lg:border-t-0 lg:border-l"
            >
                <div className="flex items-start justify-between gap-2 border-b px-4 py-3">
                    <h2 id={titleId} ref={title} tabIndex={-1} className="text-base font-semibold focus:outline-none">
                        <MarieHeader context={context} />
                    </h2>
                    <button
                        type="button"
                        onClick={hide}
                        className="focus-visible:ring-ring inline-flex min-h-11 min-w-11 items-center justify-center rounded-md border focus-visible:ring-2 focus-visible:outline-none"
                    >
                        <Minus className="size-4" aria-hidden />
                        <span className="sr-only">{t('Minimize Marie')}</span>
                    </button>
                </div>
                <div className="min-h-0 flex-1 overflow-y-auto px-4 py-3">
                    {extraTop}
                    <MarieChat caseId={caseId} maxHeight="max-h-[46vh] lg:max-h-[calc(100vh-17rem)]" {...chat} />
                </div>
            </aside>
        </>
    );
}
