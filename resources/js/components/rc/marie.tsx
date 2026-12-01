import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Check, Copy } from 'lucide-react';
import { Fragment, useId, useState, type ReactNode } from 'react';

/**
 * Marie — RadCentria's AI assistant. Named in tribute to Marie Skłodowska-Curie's legacy of bringing science
 * and radiology closer to patient care. Marie is software: not Marie Curie, not a clinician, not a person.
 * One identity across the journey; what Marie can see and do is always limited by the user's role.
 */
export type MarieContext = 'patient' | 'nurse' | 'technologist' | 'radiologist' | 'aftersign';

export const MARIE_SUBTITLES: Record<MarieContext, string> = {
    patient: 'Your Imaging Care Assistant',
    nurse: 'Clinical Screening Assistant',
    technologist: 'Imaging Protocol Assistant',
    radiologist: 'Clinical Evidence Assistant',
    aftersign: 'Care Continuity Assistant',
};

export function marieContextFor(role: string | null | undefined): MarieContext {
    return role === 'patient' || role === 'nurse' || role === 'technologist' || role === 'radiologist' ? role : 'radiologist';
}

/**
 * Original vector avatar: a teal disc, two soft radiating arcs (a nod to radiation science) and a geometric
 * "M" monogram with a small warm spark. Abstract on purpose: it must never read as a photo of a real person.
 */
export function MarieAvatar({ size = 32, className, label }: { size?: number; className?: string; label?: string }) {
    const gid = useId().replace(/:/g, '');
    return (
        <svg
            width={size}
            height={size}
            viewBox="0 0 40 40"
            className={cn('shrink-0', className)}
            role={label ? 'img' : undefined}
            aria-label={label}
            aria-hidden={label ? undefined : true}
            focusable="false"
        >
            <defs>
                <linearGradient id={`mg-${gid}`} x1="0" y1="0" x2="1" y2="1">
                    <stop offset="0" stopColor="#14b8a6" />
                    <stop offset="1" stopColor="#0f5f59" />
                </linearGradient>
            </defs>
            <circle cx="20" cy="20" r="19.25" fill={`url(#mg-${gid})`} stroke="#ffffff" strokeOpacity="0.35" strokeWidth="1.5" />
            <path d="M9.5 24.5a11 11 0 0 1 4-12.4" fill="none" stroke="#ffffff" strokeOpacity="0.35" strokeWidth="1.4" strokeLinecap="round" />
            <path d="M30.5 24.5a11 11 0 0 0-4-12.4" fill="none" stroke="#ffffff" strokeOpacity="0.35" strokeWidth="1.4" strokeLinecap="round" />
            <path d="M13.5 27V14.5l6.5 7.5 6.5-7.5V27" fill="none" stroke="#ffffff" strokeWidth="2.6" strokeLinecap="round" strokeLinejoin="round" />
            <circle cx="29.5" cy="10.5" r="2.4" fill="#fcd34d" />
        </svg>
    );
}

/** Name + context subtitle. The subtitle never claims a medical title. */
export function MarieHeader({ context, size = 32, trailing }: { context: MarieContext; size?: number; trailing?: ReactNode }) {
    const t = useT();
    return (
        <span className="flex min-w-0 items-center gap-2">
            <MarieAvatar size={size} />
            <span className="min-w-0 leading-tight">
                <span className="block text-sm font-semibold">Marie</span>
                <span className="text-muted-foreground block truncate text-xs font-normal">{t(MARIE_SUBTITLES[context])}</span>
            </span>
            {trailing}
        </span>
    );
}

/* ─────────────────────────── Safe Markdown ───────────────────────────
 * A deliberately small renderer that builds React elements (never innerHTML), so model text cannot inject
 * markup or scripts. Supports paragraphs, bullet and numbered lists, simple headings, **bold**, *italic*,
 * `code` and https links. Anything else renders as plain text.
 */
function renderInline(text: string, keyBase: string): ReactNode[] {
    const out: ReactNode[] = [];
    const re = /(\*\*[^*]+\*\*|`[^`]+`|\[[^\]]+\]\((https?:\/\/[^\s)]+)\)|\*[^*\s][^*]*\*|_[^_\s][^_]*_)/g;
    let last = 0;
    let m: RegExpExecArray | null;
    let i = 0;
    while ((m = re.exec(text))) {
        if (m.index > last) out.push(text.slice(last, m.index));
        const tok = m[0];
        const k = `${keyBase}-${i++}`;
        if (tok.startsWith('**')) out.push(<strong key={k}>{tok.slice(2, -2)}</strong>);
        else if (tok.startsWith('`'))
            out.push(
                <code key={k} className="bg-muted rounded px-1 text-[0.9em]">
                    {tok.slice(1, -1)}
                </code>,
            );
        else if (tok.startsWith('[')) {
            const label = tok.slice(1, tok.indexOf(']'));
            const href = m[2];
            out.push(
                <a key={k} href={href} target="_blank" rel="noopener noreferrer nofollow" className="text-brand-teal underline dark:text-teal-300">
                    {label}
                </a>,
            );
        } else out.push(<em key={k}>{tok.slice(1, -1)}</em>);
        last = m.index + tok.length;
    }
    if (last < text.length) out.push(text.slice(last));
    return out;
}

export function SafeMarkdown({ text, className }: { text: string; className?: string }) {
    const lines = (text ?? '').replace(/\r\n/g, '\n').split('\n');
    const blocks: ReactNode[] = [];
    let list: { ordered: boolean; items: string[] } | null = null;
    let para: string[] = [];
    const flushPara = () => {
        if (para.length) {
            const k = `p${blocks.length}`;
            blocks.push(
                <p key={k}>
                    {para.map((l, i) => (
                        <Fragment key={i}>
                            {i > 0 && <br />}
                            {renderInline(l, `${k}-${i}`)}
                        </Fragment>
                    ))}
                </p>,
            );
            para = [];
        }
    };
    const flushList = () => {
        if (list) {
            const k = `l${blocks.length}`;
            const items = list.items.map((it, i) => <li key={i}>{renderInline(it, `${k}-${i}`)}</li>);
            blocks.push(
                list.ordered ? (
                    <ol key={k} className="ml-5 list-decimal space-y-0.5">
                        {items}
                    </ol>
                ) : (
                    <ul key={k} className="ml-5 list-disc space-y-0.5">
                        {items}
                    </ul>
                ),
            );
            list = null;
        }
    };
    for (const raw of lines) {
        const line = raw.trimEnd();
        const bullet = line.match(/^\s*[-*•]\s+(.*)$/);
        const numbered = line.match(/^\s*\d+[.)]\s+(.*)$/);
        const heading = line.match(/^\s*#{1,4}\s+(.*)$/);
        if (bullet || numbered) {
            flushPara();
            const ordered = !!numbered;
            if (list && list.ordered !== ordered) flushList();
            list = list ?? { ordered, items: [] };
            list.items.push((bullet ?? numbered)![1]);
        } else if (heading) {
            flushPara();
            flushList();
            blocks.push(
                <p key={`h${blocks.length}`} className="font-semibold">
                    {renderInline(heading[1], `h${blocks.length}`)}
                </p>,
            );
        } else if (line.trim() === '') {
            flushPara();
            flushList();
        } else {
            flushList();
            para.push(line);
        }
    }
    flushPara();
    flushList();
    return <div className={cn('space-y-2 break-words', className)}>{blocks}</div>;
}

export function CopyButton({ text, className }: { text: string; className?: string }) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    return (
        <button
            type="button"
            onClick={() => {
                void navigator.clipboard?.writeText(text).then(() => {
                    setCopied(true);
                    setTimeout(() => setCopied(false), 1500);
                });
            }}
            className={cn('text-muted-foreground hover:text-foreground inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-xs', className)}
            aria-label={copied ? t('Copied') : t('Copy response')}
        >
            {copied ? <Check className="size-3.5" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
            <span aria-live="polite">{copied ? t('Copied') : t('Copy')}</span>
        </button>
    );
}

/** Typing / processing indicator with an accessible status. */
export function MarieThinking({ label }: { label?: string }) {
    const t = useT();
    return (
        <div className="flex items-center gap-2" role="status">
            <MarieAvatar size={24} />
            <span className="bg-muted inline-flex items-center gap-1 rounded-full px-3 py-1.5" aria-hidden>
                <span className="size-1.5 animate-bounce rounded-full bg-teal-700 [animation-delay:-0.2s] dark:bg-teal-300" />
                <span className="size-1.5 animate-bounce rounded-full bg-teal-700 [animation-delay:-0.1s] dark:bg-teal-300" />
                <span className="size-1.5 animate-bounce rounded-full bg-teal-700 dark:bg-teal-300" />
            </span>
            <span className="text-muted-foreground text-xs">{label ?? t('Marie is working…')}</span>
        </div>
    );
}
