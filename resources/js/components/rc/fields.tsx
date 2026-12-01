import { cn } from '@/lib/utils';
import * as React from 'react';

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
export function TriChoice({
    name,
    value,
    onChange,
    disabled,
    labels = { yes: 'Yes', no: 'No', unknown: "I don't know" },
}: {
    name: string;
    value: string | null;
    onChange: (v: string) => void;
    disabled?: boolean;
    labels?: Record<string, string>;
}) {
    return (
        <div role="radiogroup" aria-label={name} className="flex flex-wrap gap-2">
            {(['yes', 'no', 'unknown'] as const).map((opt) => (
                <button
                    key={opt}
                    type="button"
                    role="radio"
                    aria-checked={value === opt}
                    disabled={disabled}
                    onClick={() => onChange(opt)}
                    className={cn(
                        'focus-visible:ring-ring min-w-16 rounded-md border px-3 py-1.5 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:opacity-60',
                        value === opt
                            ? 'border-brand-navy bg-brand-navy text-white dark:border-teal-400 dark:bg-teal-400 dark:text-neutral-950'
                            : 'bg-card hover:bg-neutral-50',
                    )}
                >
                    {labels[opt]}
                </button>
            ))}
        </div>
    );
}
