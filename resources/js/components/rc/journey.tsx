import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Check, Circle, CircleDot, MinusCircle, OctagonAlert, X } from 'lucide-react';

export interface CareStage {
    key: string;
    label: string;
    status: 'done' | 'current' | 'blocked' | 'upcoming' | 'canceled' | 'not_applicable';
    owner: string | null;
    note: string | null;
}

export interface CareTimelineData {
    stages: CareStage[];
    current: string | null;
    urgent: boolean;
    canceled: boolean;
}

const statusText: Record<CareStage['status'], string> = {
    done: 'Completed',
    current: 'In progress',
    blocked: 'Blocked',
    upcoming: 'Upcoming',
    canceled: 'Canceled',
    not_applicable: 'Not applicable',
};

const statusIcon = { done: Check, current: CircleDot, blocked: OctagonAlert, upcoming: Circle, canceled: X, not_applicable: MinusCircle };

const statusClass: Record<CareStage['status'], string> = {
    done: 'border-brand-teal bg-brand-teal text-white',
    current: 'border-brand-teal bg-background text-brand-teal dark:text-teal-300 dark:border-teal-300',
    blocked: 'border-red-700 bg-red-50 text-red-800 dark:bg-red-950 dark:text-red-200 dark:border-red-400',
    upcoming: 'border-border bg-background text-muted-foreground',
    canceled: 'border-border bg-muted text-muted-foreground',
    not_applicable: 'border-border bg-muted text-muted-foreground',
};

/**
 * Care timeline: Preparation → Screening → Protocol → Acquisition → Report → Follow-up, computed on the server
 * from recorded state only. Each stage has a text status and an icon (never color alone), and the current stage
 * names who acts next.
 */
export function CareTimeline({ data, title, className }: { data: CareTimelineData; title?: string; className?: string }) {
    const t = useT();
    const current = data.stages.find((s) => s.status === 'current' || s.status === 'blocked');
    return (
        <section aria-labelledby="care-h" className={cn('bg-card rounded-xl border p-4', className)}>
            <h2 id="care-h" className="text-sm font-semibold">
                {title ?? t('Care timeline')}
            </h2>
            <ol className="mt-3 grid grid-cols-2 gap-x-2 gap-y-3 sm:grid-cols-3 lg:grid-cols-6">
                {data.stages.map((s, i) => {
                    const Icon = statusIcon[s.status];
                    return (
                        <li
                            key={s.key}
                            className="flex min-w-0 items-start gap-2"
                            aria-current={s.status === 'current' || s.status === 'blocked' ? 'step' : undefined}
                        >
                            <span
                                className={cn(
                                    'flex size-7 shrink-0 items-center justify-center rounded-full border-2 text-xs font-bold',
                                    statusClass[s.status],
                                )}
                            >
                                <Icon className="size-4" aria-hidden />
                            </span>
                            <span className="min-w-0 leading-tight">
                                <span className={cn('block text-xs', s.status === 'current' || s.status === 'blocked' ? 'font-semibold' : '')}>
                                    <span className="text-muted-foreground">{i + 1}.</span> {s.label}
                                </span>
                                <span
                                    className={cn(
                                        'block text-[11px]',
                                        s.status === 'blocked' ? 'font-semibold text-red-800 dark:text-red-300' : 'text-muted-foreground',
                                    )}
                                >
                                    {t(statusText[s.status])}
                                </span>
                            </span>
                        </li>
                    );
                })}
            </ol>
            {current && (current.owner || current.note) && (
                <p
                    className={cn(
                        'mt-3 rounded-md px-3 py-2 text-sm',
                        current.status === 'blocked'
                            ? 'bg-red-50 text-red-900 dark:bg-red-950 dark:text-red-100'
                            : 'bg-teal-50 text-teal-950 dark:bg-teal-950 dark:text-teal-50',
                    )}
                >
                    {current.owner && (
                        <>
                            <span className="font-semibold">{t('Next: :owner', { owner: current.owner })}</span>
                            {current.note ? ' — ' : ''}
                        </>
                    )}
                    {current.note}
                </p>
            )}
            {data.canceled && <p className="text-muted-foreground mt-3 text-sm">{t('This exam was canceled.')}</p>}
        </section>
    );
}
