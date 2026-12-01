import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import * as React from 'react';
import { useEffect, useRef, useState } from 'react';

export function Textarea({ className, ...props }: React.ComponentProps<'textarea'>) {
    return (
        <textarea
            className={cn(
                'border-input placeholder:text-muted-foreground focus-visible:ring-ring bg-background flex min-h-20 w-full rounded-md border px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:outline-none disabled:opacity-50',
                className,
            )}
            {...props}
        />
    );
}

export function NativeSelect({ className, ...props }: React.ComponentProps<'select'>) {
    return (
        <select
            className={cn(
                'border-input focus-visible:ring-ring bg-background h-9 w-full rounded-md border px-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:outline-none disabled:opacity-50',
                className,
            )}
            {...props}
        />
    );
}

export function FieldLabel({ htmlFor, children, hint }: { htmlFor: string; children: React.ReactNode; hint?: string }) {
    return (
        <label htmlFor={htmlFor} className="mb-1 block text-xs font-medium">
            {children}
            {hint && <span className="text-muted-foreground font-normal"> — {hint}</span>}
        </label>
    );
}

export function Panel({
    title,
    children,
    actions,
    className,
    id,
}: {
    title: React.ReactNode;
    children: React.ReactNode;
    actions?: React.ReactNode;
    className?: string;
    id?: string;
}) {
    return (
        <section aria-labelledby={id} className={cn('bg-card rounded-xl border', className)}>
            <div className="flex items-center justify-between gap-2 border-b px-4 py-2.5">
                <h2 id={id} className="text-sm font-semibold">
                    {title}
                </h2>
                {actions}
            </div>
            <div className="p-4">{children}</div>
        </section>
    );
}

/** Tri-state answer buttons (yes / no / unknown) — keyboard accessible radio group. */
/**
 * Yes / No / I don't know as an ARIA radio group (WAI-ARIA APG): one tab stop (roving tabindex), arrow keys move
 * AND select, Home/End jump. While a save is in flight the group is aria-disabled but keeps focus (a disabled
 * button would drop keyboard focus). "I don't know" is a real answer, never a negative.
 */
const TRI = ['yes', 'no', 'unknown'] as const;
export function TriChoice({
    name,
    value,
    onChange,
    disabled,
    labels,
    labelledBy,
    describedBy,
}: {
    name: string;
    value: string | null;
    onChange: (v: string) => void;
    disabled?: boolean;
    labels?: Record<string, string>;
    labelledBy?: string;
    describedBy?: string;
}) {
    const t = useT();
    const text = labels ?? { yes: t('Yes'), no: t('No'), unknown: t("I don't know") };
    const refs = useRef<(HTMLButtonElement | null)[]>([]);
    // Optimistic selection: shown immediately (APG), replaced by the saved value when the server confirms it.
    const [pending, setPending] = useState<string | null>(null);
    useEffect(() => setPending(null), [value]);
    const shown = pending ?? value;
    const current = TRI.indexOf((shown ?? '') as (typeof TRI)[number]);
    const choose = (i: number) => {
        refs.current[i]?.focus();
        if (!disabled && TRI[i] !== shown) {
            setPending(TRI[i]);
            onChange(TRI[i]);
        }
    };
    const onKey = (e: React.KeyboardEvent, i: number) => {
        const next = { ArrowRight: i + 1, ArrowDown: i + 1, ArrowLeft: i - 1, ArrowUp: i - 1, Home: 0, End: TRI.length - 1 }[e.key];
        if (next === undefined) return;
        e.preventDefault();
        choose((next + TRI.length) % TRI.length);
    };
    return (
        <div
            role="radiogroup"
            aria-label={labelledBy ? undefined : name}
            aria-labelledby={labelledBy}
            aria-describedby={describedBy}
            aria-disabled={disabled || undefined}
            className="flex flex-wrap gap-2"
        >
            {TRI.map((opt, i) => (
                <button
                    key={opt}
                    ref={(el) => {
                        refs.current[i] = el;
                    }}
                    type="button"
                    role="radio"
                    aria-checked={shown === opt}
                    tabIndex={(current === -1 ? i === 0 : current === i) ? 0 : -1}
                    onKeyDown={(e) => onKey(e, i)}
                    onClick={() => choose(i)}
                    className={cn(
                        'focus-visible:ring-ring min-h-11 min-w-20 rounded-md border px-3 py-2 text-sm font-medium focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none aria-disabled:opacity-60 motion-safe:transition-colors',
                        shown === opt
                            ? 'border-brand-navy bg-brand-navy text-white dark:border-teal-400 dark:bg-teal-400 dark:text-neutral-950'
                            : 'bg-card hover:bg-neutral-50 dark:hover:bg-neutral-800',
                    )}
                >
                    {shown === opt && <span aria-hidden="true">✓ </span>}
                    {text[opt]}
                </button>
            ))}
        </div>
    );
}
