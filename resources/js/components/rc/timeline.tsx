import { formatDateTime } from '@/components/rc/status';
import { type TimelineEvent } from '@/types/case';

export function Timeline({ events }: { events: TimelineEvent[] }) {
    if (!events.length) return <p className="text-muted-foreground text-sm">No events yet.</p>;
    return (
        <ol className="relative space-y-3 border-l pl-4">
            {[...events].reverse().map((e) => (
                <li key={e.id} className="relative">
                    <span className="bg-brand-teal absolute top-1.5 -left-[21px] size-2.5 rounded-full ring-4 ring-white dark:ring-neutral-950" aria-hidden />
                    <p className="text-sm font-medium">
                        {e.label}
                        {e.to && (
                            <span className="text-muted-foreground font-normal">
                                {' '}
                                → {e.to.replaceAll('_', ' ').toLowerCase()}
                            </span>
                        )}
                    </p>
                    <p className="text-muted-foreground text-xs">
                        {e.actor}
                        {e.role && e.role !== 'system' ? ` (${e.role})` : ''} · {formatDateTime(e.at)}
                        {e.version ? ` · v${e.version}` : ''}
                        {e.fields.length > 0 && e.type.startsWith('facts') ? ` · ${e.fields.join(', ')}` : ''}
                    </p>
                </li>
            ))}
        </ol>
    );
}
