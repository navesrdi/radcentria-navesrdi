import { formatDateTime } from '@/components/rc/status';
import { useT } from '@/lib/i18n';
import { type ResponseMeta, type TraceStep } from '@/types/case';
import { AlertCircle, Bot, CheckCircle2, FlaskConical, ShieldAlert, ShieldCheck, Sparkles, Wrench } from 'lucide-react';

const icon = { model: Bot, tool: Wrench, guard: ShieldCheck, final: CheckCircle2, error: AlertCircle };

/** Visible agent work: each model call and tool step. Labels are translated; technical details stay as recorded. */
export function AgentTrace({ steps, running }: { steps: TraceStep[]; running?: boolean }) {
    const t = useT();
    if (!steps.length && !running) return null;
    return (
        <ol className="bg-muted/50 space-y-1 rounded-md border border-dashed p-2 text-xs" aria-label={t('Steps Marie took')}>
            {steps.map((s) => {
                const Icon = icon[s.type] ?? Bot;
                return (
                    <li key={s.seq} className="flex items-start gap-1.5">
                        <Icon
                            className={`mt-0.5 size-3.5 shrink-0 ${s.type === 'error' ? 'text-red-700' : s.type === 'guard' ? 'text-amber-700 dark:text-amber-300' : 'text-teal-700 dark:text-teal-300'}`}
                            aria-hidden
                        />
                        <span>
                            <span className="font-medium">{t(s.label)}</span>
                            {s.detail && <span className="text-muted-foreground"> — {t(s.detail)}</span>}
                        </span>
                    </li>
                );
            })}
            {running && (
                <li className="text-muted-foreground flex items-center gap-1.5">
                    <span className="size-2 animate-pulse rounded-full bg-teal-600" aria-hidden /> {t('Working…')}
                </li>
            )}
        </ol>
    );
}

type Kind = ResponseMeta['kind'];

/** Old messages (before response metadata existed) fall back to the recorded mode. */
export function responseKind(meta?: ResponseMeta | null, mode?: string | null): Kind | null {
    if (meta?.kind) return meta.kind;
    if (mode === 'offline') return 'offline_scripted';
    if (mode === 'live') return 'live_ai';
    return null;
}

const kindStyle: Record<Kind, { label: string; short: string; icon: typeof Sparkles; cls: string }> = {
    live_ai: {
        short: 'AI · live',
        label: 'AI-generated (live model)',
        icon: Sparkles,
        cls: 'border-teal-300 bg-teal-50 text-teal-900 dark:bg-teal-950 dark:text-teal-200',
    },
    offline_scripted: {
        short: 'Scripted demo · not live AI',
        label: 'Offline demo mode: scripted, not live AI',
        icon: FlaskConical,
        cls: 'border-amber-400 bg-amber-50 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    },
    fallback: {
        short: 'Fallback · no AI answer',
        label: 'Fallback: no validated AI answer',
        icon: ShieldAlert,
        cls: 'border-amber-400 bg-amber-50 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    },
    safety_rule: {
        short: 'Safety rule · not AI',
        label: 'Deterministic safety rule: not AI',
        icon: ShieldCheck,
        cls: 'border-red-300 bg-red-50 text-red-900 dark:bg-red-950 dark:text-red-200',
    },
};

/** What produced this answer. A scripted or fallback reply is never shown as live AI. */
export function ResponseOrigin({ meta, mode }: { meta?: ResponseMeta | null; mode?: string | null }) {
    const t = useT();
    const kind = responseKind(meta, mode);
    if (!kind) return null;
    const k = kindStyle[kind];
    return (
        <span className={`inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-semibold ${k.cls}`} title={t(k.label)}>
            <k.icon className="size-3" aria-hidden /> {t(k.short)}
            <span className="sr-only"> — {t(k.label)}</span>
        </span>
    );
}

/** Backwards-compatible badge (mode only). */
export function ModeBadge({ mode }: { mode?: string | null }) {
    return <ResponseOrigin mode={mode} />;
}

/**
 * Collapsible technical transparency, out of the main conversation. Professionals see the model, validation and
 * every step; patients see the origin, time, validation and an audit reference. Never prompts, keys or other users' data.
 */
export function ResponseDetails({
    meta,
    mode,
    trace,
    audience,
    caseVersion,
    ruleIds = [],
}: {
    meta?: ResponseMeta | null;
    mode?: string | null;
    trace?: TraceStep[];
    audience: 'patient' | 'professional';
    caseVersion?: number | null;
    ruleIds?: string[];
}) {
    const t = useT();
    const kind = responseKind(meta, mode);
    return (
        <details className="group mt-1 text-xs">
            <summary className="text-muted-foreground hover:text-foreground cursor-pointer select-none">
                {audience === 'professional' ? t('Technical audit') : t('About this answer')}
            </summary>
            <dl className="bg-muted/40 mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 rounded-md border p-2">
                {kind && (
                    <>
                        <dt className="text-muted-foreground">{t('Origin')}</dt>
                        <dd>{t(kindStyle[kind].label)}</dd>
                    </>
                )}
                {audience === 'professional' && meta?.model && (
                    <>
                        <dt className="text-muted-foreground">{t('Model')}</dt>
                        <dd className="font-mono">{meta.model}</dd>
                    </>
                )}
                {meta?.completedAt && (
                    <>
                        <dt className="text-muted-foreground">{t('Time')}</dt>
                        <dd>{formatDateTime(meta.completedAt)}</dd>
                    </>
                )}
                {meta && audience === 'professional' && (
                    <>
                        <dt className="text-muted-foreground">{t('Validation')}</dt>
                        <dd>{meta.validated ? t('Passed the response schema check') : t('Did not pass: a neutral fallback was shown')}</dd>
                        <dt className="text-muted-foreground">{t('Audit reference')}</dt>
                        <dd className="font-mono">run #{meta.runId}</dd>
                    </>
                )}
                {audience === 'professional' && caseVersion != null && (
                    <>
                        <dt className="text-muted-foreground">{t('Case version')}</dt>
                        <dd className="font-mono">v{caseVersion}</dd>
                    </>
                )}
                {audience === 'professional' && ruleIds.length > 0 && (
                    <>
                        <dt className="text-muted-foreground">{t('Rule ids')}</dt>
                        <dd className="font-mono break-all">{ruleIds.join(', ')}</dd>
                    </>
                )}
                <dt className="text-muted-foreground">{t('Clinical status')}</dt>
                <dd>{t('Set only by deterministic rules and authorized clinicians, never by Marie.')}</dd>
            </dl>
            {audience === 'professional' && trace && trace.length > 0 && (
                <div className="mt-1">
                    <AgentTrace steps={trace} />
                </div>
            )}
        </details>
    );
}
