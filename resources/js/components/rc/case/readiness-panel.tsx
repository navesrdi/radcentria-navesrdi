import { Panel } from '@/components/rc/fields';
import { useT } from '@/lib/i18n';
import { CheckCircle2, Circle, MinusCircle, OctagonAlert } from 'lucide-react';

export interface ReadinessRow {
    key: string;
    label: string;
    status: 'ok' | 'pending' | 'blocked' | 'not_applicable';
    detail: string | null;
    owner: string | null;
}

const ICON = { ok: CheckCircle2, pending: Circle, blocked: OctagonAlert, not_applicable: MinusCircle };
const TEXT = { ok: 'Ready', pending: 'Pending', blocked: 'Blocked', not_applicable: 'Not applicable' };
const CLS = {
    ok: 'text-teal-800 dark:text-teal-300',
    pending: 'text-amber-800 dark:text-amber-300',
    blocked: 'text-red-800 dark:text-red-300',
    not_applicable: 'text-muted-foreground',
};

/** Clinical Readiness: a projection of the safety guard (icon + text, no probabilities, nothing authorized here). */
export function ReadinessPanel({ rows }: { rows: ReadinessRow[] }) {
    const t = useT();
    return (
        <Panel title={t('Clinical readiness for acquisition')} id="readiness-h">
            <ul className="grid gap-1.5 text-sm sm:grid-cols-2">
                {rows.map((r) => {
                    const Icon = ICON[r.status];
                    return (
                        <li key={r.key} className="flex items-start gap-2 rounded border p-2">
                            <Icon className={`mt-0.5 size-4 shrink-0 ${CLS[r.status]}`} aria-hidden />
                            <span className="min-w-0">
                                <span className="font-medium">{r.label}</span>{' '}
                                <span className={`text-xs font-semibold ${CLS[r.status]}`}>· {t(TEXT[r.status])}</span>
                                {r.detail && <span className="text-muted-foreground block text-xs break-words">{r.detail}</span>}
                                {r.owner && r.status !== 'ok' && r.status !== 'not_applicable' && (
                                    <span className="block text-xs">{t('Who acts: :who', { who: r.owner })}</span>
                                )}
                            </span>
                        </li>
                    );
                })}
            </ul>
            <p className="text-muted-foreground mt-2 text-xs">
                {t('Derived from the deterministic rules and the workflow; this view authorizes nothing.')}
            </p>
        </Panel>
    );
}
