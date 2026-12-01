import { ScreeningPill, StatusPill, formatDateTime } from '@/components/rc/status';
import AppLayout from '@/layouts/app-layout';
import { type SharedData } from '@/types';
import { type WorklistRow } from '@/types/case';
import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import { ArrowRight, CheckCircle2, ClipboardList, FlaskConical, Inbox, Lock, PauseCircle, Siren, Stethoscope } from 'lucide-react';
import { useState } from 'react';

import { t } from '@/lib/i18n';
interface Props {
    queue: WorklistRow[];
    others: WorklistRow[];
    completed: WorklistRow[];
    policy: { presetLabel: string; protocol_assignment_actor: string; nursing_verification_required: boolean };
    sandboxCaseId: number | null;
    careTasks: CareTaskRow[];
    [key: string]: unknown;
}

interface CareTaskRow {
    id: number;
    caseId: number;
    reference: string;
    patient: string;
    kind: string;
    status: 'OPEN' | 'RESOLVED';
    source: string;
    createdAt: string;
    assignee: string;
    resolution: string | null;
    resolvedAt: string | null;
}

/** Post-exam tasks (e.g. symptoms reported after the case was closed): owner, date, status, mandatory human resolution. */
function CareTasks({ tasks }: { tasks: CareTaskRow[] }) {
    const [open, setOpen] = useState<number | null>(null);
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    if (!tasks.length) return null;
    return (
        <section aria-labelledby="q-tasks">
            <h2 id="q-tasks" className="mb-2 flex items-center gap-1.5 text-sm font-semibold">
                <ClipboardList className="size-4" aria-hidden /> {t('Post-exam tasks')}{' '}
                <span className="text-muted-foreground font-normal">
                    ({tasks.filter((x) => x.status === 'OPEN').length} {t('open')})
                </span>
            </h2>
            <ul className="bg-card divide-y rounded-lg border text-sm">
                {tasks.map((task) => (
                    <li key={task.id} className="p-3">
                        <div className="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p className="font-medium">
                                    {task.status === 'OPEN' ? (
                                        <span className="mr-1.5 inline-flex items-center gap-1 rounded bg-red-700 px-1.5 py-0.5 text-[11px] font-bold text-white">
                                            <Siren className="size-3" aria-hidden /> {t('Open item')}
                                        </span>
                                    ) : (
                                        <span className="mr-1.5 inline-flex items-center gap-1 rounded bg-teal-50 px-1.5 py-0.5 text-[11px] font-semibold text-teal-900 ring-1 ring-teal-300 dark:bg-teal-950 dark:text-teal-100">
                                            <CheckCircle2 className="size-3" aria-hidden /> {t('Resolved')}
                                        </span>
                                    )}
                                    {task.kind} · {task.patient}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {task.reference} · {t('Reported :time', { time: formatDateTime(task.createdAt) })} ·{' '}
                                    {t('Owner: :role', { role: task.assignee })}
                                </p>
                                {task.resolution && (
                                    <p className="mt-1 text-xs">
                                        {t('Resolution:')} {task.resolution}
                                    </p>
                                )}
                            </div>
                            {task.status === 'OPEN' && open !== task.id && (
                                <button
                                    type="button"
                                    className="text-brand-teal min-h-9 text-sm font-medium underline"
                                    onClick={() => {
                                        setOpen(task.id);
                                        setText('');
                                    }}
                                >
                                    {t('Resolve after assessment')}
                                </button>
                            )}
                        </div>
                        {open === task.id && (
                            <form
                                className="mt-2 space-y-2"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    setBusy(true);
                                    router.post(
                                        route('care-tasks.resolve', task.id),
                                        { resolution: text },
                                        {
                                            preserveScroll: true,
                                            onFinish: () => {
                                                setBusy(false);
                                                setOpen(null);
                                            },
                                        },
                                    );
                                }}
                            >
                                <label htmlFor={`res-${task.id}`} className="block text-xs font-medium">
                                    {t('What was done (required, recorded with your name)')}
                                </label>
                                <textarea
                                    id={`res-${task.id}`}
                                    required
                                    minLength={5}
                                    value={text}
                                    onChange={(e) => setText(e.target.value)}
                                    className="bg-background w-full rounded-md border p-2 text-sm"
                                    rows={2}
                                />
                                <div className="flex gap-2">
                                    <button
                                        type="submit"
                                        disabled={busy || text.trim().length < 5}
                                        className="bg-brand-navy min-h-9 rounded-md px-3 text-sm font-medium text-white disabled:opacity-60"
                                    >
                                        {t('Record resolution')}
                                    </button>
                                    <button type="button" className="min-h-9 rounded-md border px-3 text-sm" onClick={() => setOpen(null)}>
                                        {t('Cancel')}
                                    </button>
                                </div>
                            </form>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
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
                                {!r.nextAction && r.nextActionBlocked && (
                                    <div className="mt-1 inline-flex items-center gap-1 text-xs text-amber-800 dark:text-amber-300">
                                        <Lock className="size-3" aria-hidden />{' '}
                                        {t('Blocked: :action (see the case)', { action: r.nextActionBlocked })}
                                    </div>
                                )}
                                {r.owner && <div className="text-muted-foreground mt-0.5 text-xs">{t('Acts next: :who', { who: r.owner })}</div>}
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
                                    {t('Open')} <ArrowRight className="size-3.5" aria-hidden />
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
    const { queue, others, completed, policy, sandboxCaseId, careTasks } = usePage<Props>().props;
    usePoll(8000, { only: ['queue', 'others', 'completed', 'careTasks'] });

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

                <CareTasks tasks={careTasks ?? []} />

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
