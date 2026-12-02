import { FieldLabel, Textarea } from '@/components/rc/fields';
import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { type UrgentAlertItem } from '@/types/case';
import { router } from '@inertiajs/react';
import { CheckCircle2, Circle, History, Loader2, Siren, Stethoscope } from 'lucide-react';
import { useState } from 'react';

export interface UrgentData {
    active: boolean;
    resolverRoles: string[];
    can: { acknowledge: boolean; assess: boolean; refer: boolean; resolve: boolean };
    alerts: UrgentAlertItem[];
}

const STAGES = ['registered', 'acknowledged', 'in_assessment', 'referred', 'resolved'] as const;

const EVENT_LABEL: Record<string, string> = {
    raised: 'Alert registered',
    acknowledged: 'Acknowledged',
    assessment: 'In-person assessment recorded',
    referred: 'Referred for physician review',
    resolved: 'Resolved',
};

/**
 * Urgent alert lifecycle for the care team: registered → acknowledged → in assessment → (physician review requested)
 * → resolved. Acknowledging or referring never resolves the alert; resolution needs a documented assessment and a role
 * allowed by the institution's policy (checked again on the server). Resolving urgency is not an exam clearance.
 */
export function UrgentPanel({ caseId, version, locked, data }: { caseId: number; version: number; locked: boolean; data: UrgentData }) {
    const t = useT();
    const open = data.alerts.find((a) => a.status === 'OPEN') ?? null;
    const past = data.alerts.filter((a) => a.status !== 'OPEN');
    if (!open && past.length === 0 && !data.active) return null;

    return (
        <section
            id="urgent-panel"
            aria-labelledby="urgent-h"
            className={`rounded-xl border-2 p-4 ${open || data.active ? 'border-red-600 bg-red-50/70 dark:bg-red-950/40' : 'bg-card border-border'}`}
        >
            <h2 id="urgent-h" className="flex items-center gap-2 font-semibold">
                <Siren className={`size-5 ${open || data.active ? 'text-red-700 dark:text-red-300' : 'text-muted-foreground'}`} aria-hidden />
                {open || data.active ? t('Urgent alert: assessment needed') : t('Urgent alerts (history)')}
            </h2>
            {open ? (
                <OpenAlert caseId={caseId} version={version} locked={locked} alert={open} data={data} />
            ) : (
                data.active && (
                    <p className="mt-1 text-sm">
                        {t('Urgent symptoms are recorded on this case. Document the assessment with "Resolve urgent alert".')}
                    </p>
                )
            )}
            {past.length > 0 && (
                <details className="mt-3 text-sm">
                    <summary className="cursor-pointer font-medium">
                        <History className="mr-1 inline size-4" aria-hidden />
                        {t('Resolved alerts (:n)', { n: past.length })}
                    </summary>
                    <ul className="mt-2 space-y-3">
                        {past.map((a) => (
                            <li key={a.id} className="rounded-md border p-2">
                                <p className="font-medium">
                                    {a.sourceLabel} · {formatDateTime(a.raisedAt)}
                                </p>
                                <EventList alert={a} />
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </section>
    );
}

function Stepper({ stage, referred }: { stage: string; referred: boolean }) {
    const t = useT();
    const reached = STAGES.indexOf(stage as (typeof STAGES)[number]);
    const labels: Record<string, string> = {
        registered: t('Registered'),
        acknowledged: t('Acknowledged'),
        in_assessment: t('In assessment'),
        referred: t('Physician review'),
        resolved: t('Resolved'),
    };
    return (
        <ol className="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs" aria-label={t('Alert progress')}>
            {STAGES.filter((s) => s !== 'referred' || referred).map((s) => {
                const done = STAGES.indexOf(s) <= reached;
                return (
                    <li
                        key={s}
                        className={`flex items-center gap-1 ${done ? 'font-semibold' : 'text-muted-foreground'}`}
                        aria-current={s === stage ? 'step' : undefined}
                    >
                        {done ? (
                            <CheckCircle2 className="size-4 text-teal-700 dark:text-teal-300" aria-hidden />
                        ) : (
                            <Circle className="size-4" aria-hidden />
                        )}
                        {labels[s]}
                        <span className="sr-only">{done ? t('(done)') : t('(pending)')}</span>
                    </li>
                );
            })}
        </ol>
    );
}

function EventList({ alert }: { alert: UrgentAlertItem }) {
    const t = useT();
    if (!alert.events?.length) return null;
    return (
        <ol className="mt-2 space-y-1.5 border-l-2 pl-3 text-xs">
            {alert.events.map((e) => (
                <li key={e.id}>
                    <span className="font-semibold">{t(EVENT_LABEL[e.kind] ?? e.kind)}</span>
                    {e.by ? ` · ${e.by}` : ''}
                    {e.role ? ` (${e.role})` : ''} · {formatDateTime(e.at)}
                    {e.note && <span className="block whitespace-pre-line">{e.note}</span>}
                    {e.actionTaken && (
                        <span className="block whitespace-pre-line">
                            <span className="font-medium">{t('Action taken')}:</span> {e.actionTaken}
                        </span>
                    )}
                </li>
            ))}
        </ol>
    );
}

function OpenAlert({
    caseId,
    version,
    locked,
    alert,
    data,
}: {
    caseId: number;
    version: number;
    locked: boolean;
    alert: UrgentAlertItem;
    data: UrgentData;
}) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const [assessment, setAssessment] = useState('');
    const [actionTaken, setActionTaken] = useState('');
    const [question, setQuestion] = useState('');
    const [resolution, setResolution] = useState('');
    const disabled = busy || locked;
    const referred = alert.events?.some((e) => e.kind === 'referred') ?? false;
    const send = (url: string, body: Record<string, unknown>, reset?: () => void) => {
        setBusy(true);
        router.post(url, { version, ...body } as never, { preserveScroll: true, onSuccess: () => reset?.(), onFinish: () => setBusy(false) });
    };
    const step = (s: string, body: Record<string, unknown> = {}, reset?: () => void) =>
        send(route('urgent.step', [caseId, alert.id, s]), body, reset);
    const physicianOnly = data.resolverRoles.length === 1 && data.resolverRoles[0] === 'radiologist';

    return (
        <div data-status={alert.status}>
            <p className="mt-1 text-sm">
                {alert.sourceLabel}
                {alert.raisedBy ? ` · ${alert.raisedBy}` : ''} · {formatDateTime(alert.raisedAt)}
            </p>
            <p className="mt-1 text-sm">
                {t('Assess the patient in person before any routine step. Acknowledging or requesting review does not resolve the alert.')}
            </p>
            <Stepper stage={alert.stage} referred={referred} />
            <EventList alert={alert} />

            <div className="mt-3 grid gap-3 lg:grid-cols-2">
                {data.can.acknowledge && alert.stage === 'registered' && (
                    <div className="lg:col-span-2">
                        <Button type="button" disabled={disabled} onClick={() => step('acknowledge')}>
                            {busy && <Loader2 className="size-4 animate-spin" aria-hidden />} {t('Acknowledge alert')}
                        </Button>
                    </div>
                )}

                {data.can.assess && (
                    <form
                        className="bg-background space-y-2 rounded-lg border p-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            step('assess', { assessment, action_taken: actionTaken }, () => {
                                setAssessment('');
                                setActionTaken('');
                            });
                        }}
                    >
                        <h3 className="flex items-center gap-1.5 text-sm font-semibold">
                            <Stethoscope className="size-4" aria-hidden /> {t('Document the assessment')}
                        </h3>
                        <FieldLabel htmlFor={`ua-${alert.id}`}>{t('In-person assessment')}</FieldLabel>
                        <Textarea id={`ua-${alert.id}`} value={assessment} onChange={(e) => setAssessment(e.target.value)} rows={2} />
                        <FieldLabel htmlFor={`ut-${alert.id}`}>{t('Action taken')}</FieldLabel>
                        <Textarea id={`ut-${alert.id}`} value={actionTaken} onChange={(e) => setActionTaken(e.target.value)} rows={2} />
                        <Button type="submit" variant="outline" disabled={disabled || !assessment.trim() || !actionTaken.trim()}>
                            {t('Save assessment')}
                        </Button>
                    </form>
                )}

                {data.can.refer && (
                    <form
                        className="bg-background space-y-2 rounded-lg border p-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            step('refer', { question }, () => setQuestion(''));
                        }}
                    >
                        <h3 className="text-sm font-semibold">{t('Request physician review')}</h3>
                        <FieldLabel htmlFor={`uq-${alert.id}`}>{t('Question for the radiologist')}</FieldLabel>
                        <Textarea id={`uq-${alert.id}`} value={question} onChange={(e) => setQuestion(e.target.value)} rows={2} />
                        <Button type="submit" variant="outline" disabled={disabled || !question.trim()}>
                            {t('Request physician review')}
                        </Button>
                        <p className="text-muted-foreground text-xs">{t('Simulation: nobody outside this platform is notified.')}</p>
                    </form>
                )}

                {data.can.resolve ? (
                    <form
                        className="bg-background space-y-2 rounded-lg border-2 border-red-600 p-3 lg:col-span-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            send(route('cases.action', [caseId, 'resolve_urgent_alert']), { reason: resolution }, () => setResolution(''));
                        }}
                    >
                        <h3 className="text-sm font-semibold">{t('Resolve the alert')}</h3>
                        {!alert.hasAssessment && (
                            <p className="text-sm text-red-800 dark:text-red-200">{t('Document the in-person assessment first.')}</p>
                        )}
                        <FieldLabel htmlFor={`ur-${alert.id}`}>{t('Resolution and justification')}</FieldLabel>
                        <Textarea id={`ur-${alert.id}`} value={resolution} onChange={(e) => setResolution(e.target.value)} rows={2} />
                        <Button type="submit" variant="destructive" disabled={disabled || !alert.hasAssessment || !resolution.trim()}>
                            {t('Resolve alert')}
                        </Button>
                        <p className="text-muted-foreground text-xs">
                            {t('Resolving the alert does not approve contrast, a protocol or the exam: the remaining checks stay in place.')}
                        </p>
                    </form>
                ) : (
                    <p className="rounded-md border border-dashed p-3 text-sm lg:col-span-2">
                        {physicianOnly
                            ? t(
                                  "Under this institution's policy, a physician resolves urgent alerts. Document your assessment and request physician review.",
                              )
                            : t('Your role cannot resolve urgent alerts. Notify a nurse or radiologist.')}
                    </p>
                )}
            </div>
        </div>
    );
}
