import { ScreeningPill, StatusPill, formatDateTime } from '@/components/rc/status';
import AppLayout from '@/layouts/app-layout';
import { type SharedData } from '@/types';
import { type WorklistRow } from '@/types/case';
import { Head, Link, usePage, usePoll } from '@inertiajs/react';
import { ArrowRight, FlaskConical, Inbox, PauseCircle, Siren, Stethoscope } from 'lucide-react';

import { t } from '@/lib/i18n';
interface Props {
    queue: WorklistRow[];
    others: WorklistRow[];
    completed: WorklistRow[];
    policy: { presetLabel: string; protocol_assignment_actor: string; nursing_verification_required: boolean };
    sandboxCaseId: number | null;
    [key: string]: unknown;
}

/** Visible priority marker (icon + text, never color alone). Rows are already sorted by priority on the server. */
function PriorityBadge({ r }: { r: WorklistRow }) {
    if (r.priority === 0)
        return (
            <span className="mb-1 inline-flex items-center gap-1 rounded bg-red-700 px-1.5 py-0.5 text-[11px] font-bold text-white">
                <Siren className="size-3" aria-hidden /> {t('Urgent alert')}
            </span>
        );
    if (r.priority === 1)
        return (
            <span className="mb-1 inline-flex items-center gap-1 rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-950 ring-1 ring-amber-400 dark:bg-amber-900 dark:text-amber-50">
                <PauseCircle className="size-3" aria-hidden /> {t('On hold — re-review')}
            </span>
        );
    if (r.priority === 2)
        return (
            <span className="mb-1 inline-flex items-center gap-1 rounded bg-sky-50 px-1.5 py-0.5 text-[11px] font-semibold text-sky-950 ring-1 ring-sky-300 dark:bg-sky-950 dark:text-sky-50">
                <Stethoscope className="size-3" aria-hidden /> {t('Needs a clinician')}
            </span>
        );
    return null;
}

function Rows({ rows, emptyText, sandboxCaseId }: { rows: WorklistRow[]; emptyText: string; sandboxCaseId: number | null }) {
    if (!rows.length) {
        return (
            <div className="text-muted-foreground flex items-center gap-2 rounded-lg border border-dashed p-6 text-sm">
                <Inbox className="size-4" aria-hidden /> {emptyText}
            </div>
        );
    }
    return (
        <div className="bg-card overflow-hidden rounded-lg border">
            <table className="w-full text-sm">
                <thead className="bg-muted/60 text-muted-foreground text-left text-xs">
                    <tr>
                        <th scope="col" className="px-3 py-2 font-medium">
                            {t('Patient (synthetic)')}
                        </th>
                        <th scope="col" className="hidden px-3 py-2 font-medium md:table-cell">
                            {t('Exam')}
                        </th>
                        <th scope="col" className="px-3 py-2 font-medium">
                            {t('Step')}
                        </th>
                        <th scope="col" className="hidden px-3 py-2 font-medium lg:table-cell">
                            {t('Screening')}
                        </th>
                        <th scope="col" className="hidden px-3 py-2 font-medium xl:table-cell">
                            {t('Updated')}
                        </th>
                        <th scope="col" className="px-3 py-2">
                            <span className="sr-only">{t('Open')}</span>
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {rows.map((r) => (
                        <tr
                            key={r.id}
                            className={
                                r.priority === 0 ? 'bg-red-50 dark:bg-red-950/40' : r.id === sandboxCaseId ? 'bg-teal-50/60 dark:bg-teal-950/40' : ''
                            }
                        >
                            <td className="px-3 py-2.5">
                                <div className="font-medium">
                                    {r.patient}{' '}
                                    <span className="text-muted-foreground font-normal">
                                        · {r.age}
                                        {r.sex}
                                    </span>
                                </div>
                                <div className="text-muted-foreground flex flex-wrap items-center gap-1.5 text-xs">
                                    {r.reference}
                                    {r.id === sandboxCaseId && (
                                        <span className="inline-flex items-center gap-0.5 font-medium text-teal-700 dark:text-teal-300">
                                            <FlaskConical className="size-3" aria-hidden /> {t('your sandbox')}
                                        </span>
                                    )}
                                    {r.scenario === 'fhir' && <span className="font-medium text-sky-700">{t('SIIM FHIR import')}</span>}
                                </div>
                            </td>
                            <td className="hidden px-3 py-2.5 md:table-cell">
                                {r.exam}
                                {r.protocol && (
                                    <div className="text-muted-foreground text-xs">
                                        {t('Protocol')} {r.protocol}
                                    </div>
                                )}
                            </td>
                            <td className="px-3 py-2.5">
                                <PriorityBadge r={r} />
                                <div>
                                    <StatusPill tone={r.stateTone}>{r.stateLabel}</StatusPill>
                                </div>
                                {r.nextAction && (
                                    <div className="text-muted-foreground mt-1 text-xs">
                                        {t('Next:')} {r.nextAction}
                                    </div>
                                )}
                            </td>
                            <td className="hidden px-3 py-2.5 lg:table-cell">
                                <ScreeningPill status={r.screening} />
                            </td>
                            <td className="text-muted-foreground hidden px-3 py-2.5 text-xs xl:table-cell">{formatDateTime(r.updatedAt)}</td>
                            <td className="px-3 py-2.5 text-right">
                                <Link
                                    href={route('cases.show', r.id)}
                                    className="text-brand-teal inline-flex items-center gap-1 text-sm font-medium hover:underline"
                                    aria-label={t('Open case :reference for :patient', { reference: r.reference, patient: r.patient })}
                                >
                                    Open <ArrowRight className="size-3.5" aria-hidden />
                                </Link>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export default function Worklist() {
    const { auth } = usePage<SharedData>().props;
    const { queue, others, completed, policy, sandboxCaseId } = usePage<Props>().props;
    usePoll(8000, { only: ['queue', 'others', 'completed'] });

    return (
        <AppLayout breadcrumbs={[{ title: t('Worklist'), href: '/worklist' }]}>
            <Head title={t('Worklist')} />
            <div className="flex flex-1 flex-col gap-6 p-4 lg:p-6">
                <div className="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h1 className="text-xl font-semibold">{t(':role worklist', { role: auth.user.roleLabel })}</h1>
                        <p className="text-muted-foreground text-sm">
                            {auth.user.institution} · {policy.presetLabel} ·{' '}
                            {policy.protocol_assignment_actor === 'radiologist'
                                ? t('protocol assigned by the radiologist')
                                : t('protocol selected by the technologist')}
                        </p>
                    </div>
                    <p className="text-muted-foreground text-xs">{t('Updates automatically every few seconds.')}</p>
                </div>

                <section aria-labelledby="q-mine">
                    <h2 id="q-mine" className="mb-2 text-sm font-semibold">
                        {t('Needs your action')} <span className="text-muted-foreground font-normal">({queue.length})</span>
                    </h2>
                    <Rows rows={queue} emptyText={t('Nothing needs your action right now.')} sandboxCaseId={sandboxCaseId} />
                </section>

                <section aria-labelledby="q-others">
                    <h2 id="q-others" className="mb-2 text-sm font-semibold">
                        {t('In progress with others')} <span className="text-muted-foreground font-normal">({others.length})</span>
                    </h2>
                    <Rows rows={others} emptyText={t('No other active cases.')} sandboxCaseId={sandboxCaseId} />
                </section>

                {completed.length > 0 && (
                    <section aria-labelledby="q-done">
                        <h2 id="q-done" className="mb-2 text-sm font-semibold">
                            {t('Recently closed')}
                        </h2>
                        <Rows rows={completed} emptyText="" sandboxCaseId={sandboxCaseId} />
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
