import { useT } from '@/lib/i18n';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { AlertCircle, CheckCircle2, X } from 'lucide-react';
import { useEffect, useState } from 'react';

interface FlashProps extends SharedData {
    flash: { success: string | null; error: string | null };
    errors: Record<string, string>;
}

/** Shows server flash messages and validation errors. Uses role="status"/"alert" for screen readers. */
export function FlashMessages() {
    const { flash, errors } = usePage<FlashProps>().props;
    const t = useT();
    const [hidden, setHidden] = useState<string | null>(null);
    const errorList = Object.values(errors ?? {});

    useEffect(() => setHidden(null), [flash?.success, flash?.error]);

    const items: { kind: 'success' | 'error'; text: string }[] = [];
    if (flash?.error) items.push({ kind: 'error', text: flash.error });
    errorList.forEach((e) => items.push({ kind: 'error', text: e }));
    if (flash?.success) items.push({ kind: 'success', text: flash.success });

    const visible = items.filter((i) => i.text !== hidden);
    if (!visible.length) return null;

    return (
        <div className="space-y-2">
            {visible.map((i) => (
                <div
                    key={i.kind + i.text}
                    role={i.kind === 'error' ? 'alert' : 'status'}
                    className={
                        i.kind === 'error'
                            ? 'flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100'
                            : 'flex items-start gap-2 rounded-lg border border-teal-200 bg-teal-50 px-3 py-2 text-sm text-teal-900 dark:border-teal-800 dark:bg-teal-950 dark:text-teal-100'
                    }
                >
                    {i.kind === 'error' ? (
                        <AlertCircle className="mt-0.5 size-4 shrink-0" aria-hidden />
                    ) : (
                        <CheckCircle2 className="mt-0.5 size-4 shrink-0" aria-hidden />
                    )}
                    <span className="flex-1">{i.text}</span>
                    <button
                        type="button"
                        onClick={() => setHidden(i.text)}
                        className="opacity-60 hover:opacity-100"
                        aria-label={t('Dismiss message')}
                    >
                        <X className="size-4" />
                    </button>
                </div>
            ))}
        </div>
    );
}
