import { StatusPill, formatDateTime } from '@/components/rc/status';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { type WorklistRow } from '@/types/case';
import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import {
    ArrowRight,
    CheckCircle2,
    ChevronRight,
    Circle,
    ClipboardList,
    FlaskConical,
    Hourglass,
    Inbox,
    Lock,
    PauseCircle,
    Siren,
    Stethoscope,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';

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

const linkClass = 'rounded-sm font-medium underline-offset-2 hover:underline';

/** Section heading with a count; the same markup inside a <summary> for collapsible sections. */
function SectionTitle({ id, icon, children, count }: { id: string; icon?: ReactNode; children: ReactNode; count: ReactNode }) {
    return (
        <h2 id={id} className="flex items-center gap-1.5 text-sm font-semibold">
            {icon}
            {children} <span className="text-muted-foreground font-normal">({count})</span>
        </h2>
    );
}

/** A section that starts collapsed (native <details>: keyboard accessible, state kept across polling). */
function Collapsible({
    id,
    title,
    count,
    defaultOpen,
    children,
}: {
    id: string;
    title: string;
    count: number;
    defaultOpen?: boolean;
    children: ReactNode;
}) {
    return (
        <section aria-labelledby={id}>
            <details className="group" open={defaultOpen}>
                <summary className="hover:bg-muted/60 -mx-2 flex min-h-9 cursor-pointer list-none items-center gap-1 rounded-md px-2 [&::-webkit-details-marker]:hidden">
                    <ChevronRight className="text-muted-foreground size-4 shrink-0 transition-transform group-open:rotate-90" aria-hidden />
                    <SectionTitle id={id} count={count}>
                        {title}
                    </SectionTitle>
                </summary>
                <div className="mt-2">{children}</div>
            </details>
        </section>
    );
}

/** Priority marker: icon + text + contrast, never color alone. Rows are already sorted by priority on the server. */
function PriorityBadge({ priority }: { priority: number | undefined }) {
    const t = useT();
    const base = 'inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[11px] leading-4 whitespace-nowrap';
    if (priority === 0)
        return (
            <span className={cn(base, 'bg-red-700 font-bold text-white')}>
                <Siren className="size-3" aria-hidden /> {t('Urgent alert')}
            </span>
        );
    if (priority === 1)
        return (
            <span className={cn(base, 'bg-amber-100 font-semibold text-amber-950 ring-1 ring-amber-400 dark:bg-amber-900 dark:text-amber-50')}>
                <PauseCircle className="size-3" aria-hidden /> {t('On hold — re-review')}
            </span>
        );
    if (priority === 2)
        return (
            <span className={cn(base, 'bg-sky-50 font-semibold text-sky-950 ring-1 ring-sky-300 dark:bg-sky-950 dark:text-sky-50')}>
                <Stethoscope className="size-3" aria-hidden /> {t('Needs a clinician')}
            </span>
        );
    return (
        <span className={cn(base, 'text-muted-foreground')}>
            <Circle className="size-3" aria-hidden /> {t('Routine')}
        </span>
    );
}

/** The one thing to do next on this row: the next action, else why it is blocked, else who acts next. */
function PendingItem({ r }: { r: WorklistRow }) {
    const t = useT();
    if (r.nextAction) {
        const urgent = r.priority === 0;
        const Icon = urgent ? Siren : ArrowRight;
        return (
            <span className={cn('inline-flex items-start gap-1', urgent ? 'font-semibold text-red-800 dark:text-red-300' : 'text-foreground')}>
                <Icon className="mt-0.5 size-3.5 shrink-0" aria-hidden /> {r.nextAction}
            </span>
        );
    }
    if (r.nextActionBlocked)
        return (
            <span className="inline-flex items-start gap-1 text-amber-900 dark:text-amber-300">
                <Lock className="mt-0.5 size-3.5 shrink-0" aria-hidden /> {t('Blocked: :action', { action: r.nextActionBlocked })}
            </span>
        );
    if (r.owner)
        return (
            <span className="text-muted-foreground inline-flex items-start gap-1">
                <Hourglass className="mt-0.5 size-3.5 shrink-0" aria-hidden /> {t('Acts next: :who', { who: r.owner })}
            </span>
        );
    return <span className="text-muted-foreground">—</span>;
}

function Rows({
    rows,
    emptyText,
    sandboxCaseId,
    closed,
}: {
    rows: WorklistRow[];
    emptyText: string;
    sandboxCaseId: number | null;
    closed?: boolean;
}) {
    const t = useT();
    if (!rows.length) {
        return (
            <p className="text-muted-foreground flex items-center gap-2 rounded-lg border border-dashed px-3 py-2.5 text-sm">
                <Inbox className="size-4" aria-hidden /> {emptyText}
            </p>
        );
    }
    return (
        <div className="bg-card overflow-hidden rounded-lg border">
            <table className="w-full text-sm">
                <thead className="bg-muted/60 text-muted-foreground text-left text-xs">
                    <tr>
                        <th scope="col" className="py-2 pr-2 pl-3 font-medium">
                            {t('Patient')}
                        </th>
                        <th scope="col" className="hidden px-2 py-2 font-medium md:table-cell">
                            {t('Exam')}
                        </th>
                        <th scope="col" className="hidden px-2 py-2 font-medium md:table-cell">
                            {t('Status')}
                        </th>
                        {!closed && (
                            <th scope="col" className="hidden px-2 py-2 font-medium md:table-cell">
                                {t('Main pending item')}
                            </th>
                        )}
                        {!closed && (
                            <th scope="col" className="hidden px-2 py-2 font-medium lg:table-cell">
                                {t('Priority')}
                            </th>
                        )}
                        <th scope="col" className="py-2 pr-3 pl-2">
                            <span className="sr-only">{t('Open')}</span>
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {rows.map((r) => {
                        const urgent = r.priority === 0;
                        const sandbox = r.id === sandboxCaseId;
                        const href = route('cases.show', r.id);
                        const chips = (
                            <>
                                {sandbox && (
                                    <span className="inline-flex items-center gap-0.5 text-xs font-medium text-teal-800 dark:text-teal-300">
                                        <FlaskConical className="size-3" aria-hidden /> {t('your sandbox')}
                                    </span>
                                )}
                                {r.scenario === 'fhir' && (
                                    <span className="text-xs font-medium text-sky-800 dark:text-sky-300">{t('SIIM FHIR import')}</span>
                                )}
                            </>
                        );
                        return (
                            <tr key={r.id} className={urgent ? 'bg-red-50 dark:bg-red-950/40' : sandbox ? 'bg-teal-50/60 dark:bg-teal-950/30' : ''}>
                                {/* Left accent: red for an open urgent alert (paired with the icon + "Urgent alert" text). */}
                                <td
                                    className={cn(
                                        'border-l-4 py-2 pr-2 pl-2 align-top max-md:w-full max-md:max-w-0',
                                        urgent ? 'border-l-red-700' : 'border-l-transparent',
                                    )}
                                >
                                    {/* Phone: line 1 = priority + patient + exam (truncated); line 2 = main pending item, else status. */}
                                    <div className="flex items-center gap-x-1.5 gap-y-0.5 md:flex-wrap">
                                        {r.priority !== undefined && r.priority <= 2 && (
                                            <span className="shrink-0 lg:hidden">
                                                <PriorityBadge priority={r.priority} />
                                            </span>
                                        )}
                                        <Link href={href} className={cn(linkClass, 'shrink-0 md:shrink lg:whitespace-nowrap')}>
                                            {r.patient}
                                        </Link>
                                        <span className="text-muted-foreground min-w-0 truncate text-xs md:hidden">· {r.exam}</span>
                                        <span className="hidden md:contents">{chips}</span>
                                    </div>
                                    <div className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs md:hidden">
                                        {!closed && (r.nextAction || r.nextActionBlocked) ? (
                                            <PendingItem r={r} />
                                        ) : (
                                            <StatusPill tone={r.stateTone}>{r.stateLabel}</StatusPill>
                                        )}
                                        {chips}
                                    </div>
                                </td>
                                <td className="hidden px-2 py-2 align-top md:table-cell">
                                    {r.exam}
                                    {r.protocol && <span className="text-muted-foreground ml-1.5 text-xs whitespace-nowrap">{r.protocol}</span>}
                                </td>
                                <td className="hidden px-2 py-2 align-top md:table-cell">
                                    <StatusPill tone={r.stateTone}>{r.stateLabel}</StatusPill>
                                </td>
                                {!closed && (
                                    <td className="hidden px-2 py-2 align-top text-[13px] md:table-cell">
                                        <PendingItem r={r} />
                                    </td>
                                )}
                                {!closed && (
                                    <td className="hidden px-2 py-2 align-top lg:table-cell">
                                        <PriorityBadge priority={r.priority} />
                                    </td>
                                )}
                                <td className="pt-0 pr-3 pb-1 pl-2 text-right align-top">
                                    <Link
                                        href={href}
                                        className="text-brand-teal inline-flex min-h-9 items-center gap-1 rounded-sm text-sm font-medium whitespace-nowrap hover:underline"
                                        aria-label={t('Open case :reference for :patient', { reference: r.reference, patient: r.patient })}
                                    >
                                        {t('Open')} <ArrowRight className="size-3.5" aria-hidden />
                                    </Link>
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

/** Post-exam tasks (e.g. symptoms reported after the case was closed): owner, date, status, mandatory human resolution. */
function CareTaskItem({ task, editing, onEdit }: { task: CareTaskRow; editing: boolean; onEdit: (open: boolean) => void }) {
    const t = useT();
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    const isOpen = task.status === 'OPEN';
    return (
        <li className={cn('border-l-4 py-2 pr-3 pl-2', isOpen ? 'border-l-red-700' : 'border-l-transparent')}>
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                <div className="min-w-0">
                    <p className="flex flex-wrap items-center gap-x-1.5 gap-y-0.5">
                        {isOpen ? (
                            <span className="inline-flex items-center gap-1 rounded bg-red-700 px-1.5 py-0.5 text-[11px] leading-4 font-bold text-white">
                                <Siren className="size-3" aria-hidden /> {t('Open item')}
                            </span>
                        ) : (
                            <span className="inline-flex items-center gap-1 rounded bg-teal-50 px-1.5 py-0.5 text-[11px] leading-4 font-semibold text-teal-900 ring-1 ring-teal-300 dark:bg-teal-950 dark:text-teal-100">
                                <CheckCircle2 className="size-3" aria-hidden /> {t('Resolved')}
                            </span>
                        )}
                        <span className="font-medium">{task.kind}</span>
                        <span aria-hidden>·</span>
                        <Link href={route('cases.show', task.caseId)} className={linkClass}>
                            {task.patient}
                        </Link>
                    </p>
                    <p className="text-muted-foreground text-xs">
                        {t('Reported :time', { time: formatDateTime(task.createdAt) })} · {t('Owner: :role', { role: task.assignee })}
                    </p>
                    {task.resolution && (
                        <p className="mt-0.5 text-xs">
                            {t('Resolution:')} {task.resolution}
                        </p>
                    )}
                </div>
                {isOpen && !editing && (
                    <button
                        type="button"
                        className="text-brand-teal min-h-9 rounded-sm text-sm font-medium underline"
                        onClick={() => {
                            setText('');
                            onEdit(true);
                        }}
                    >
                        {t('Resolve after assessment')}
                    </button>
                )}
            </div>
            {editing && (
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
                                    onEdit(false);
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
                        <button type="button" className="min-h-9 rounded-md border px-3 text-sm" onClick={() => onEdit(false)}>
                            {t('Cancel')}
                        </button>
                    </div>
                </form>
            )}
        </li>
    );
}

function CareTasks({ tasks }: { tasks: CareTaskRow[] }) {
    const t = useT();
    const [editing, setEditing] = useState<number | null>(null);
    if (!tasks.length) return null;
    const open = tasks.filter((x) => x.status === 'OPEN');
    const resolved = tasks.filter((x) => x.status !== 'OPEN');
    const item = (task: CareTaskRow) => (
        <CareTaskItem key={task.id} task={task} editing={editing === task.id} onEdit={(on) => setEditing(on ? task.id : null)} />
    );
    return (
        <section aria-labelledby="q-tasks" className="space-y-2">
            <SectionTitle id="q-tasks" icon={<ClipboardList className="size-4" aria-hidden />} count={`${open.length} ${t('open')}`}>
                {t('Post-exam tasks')}
            </SectionTitle>
            {open.length > 0 && <ul className="bg-card divide-y overflow-hidden rounded-lg border text-sm">{open.map(item)}</ul>}
            {resolved.length > 0 && (
                <details className="group">
                    <summary className="text-muted-foreground hover:bg-muted/60 -mx-2 inline-flex min-h-9 cursor-pointer list-none items-center gap-1 rounded-md px-2 text-xs [&::-webkit-details-marker]:hidden">
                        <ChevronRight className="size-3.5 transition-transform group-open:rotate-90" aria-hidden />
                        {t('Resolved')} ({resolved.length})
                    </summary>
                    <ul className="bg-card mt-1 divide-y overflow-hidden rounded-lg border text-sm">{resolved.map(item)}</ul>
                </details>
            )}
        </section>
    );
}

export default function Worklist() {
    const t = useT();
    const { auth } = usePage<SharedData>().props;
    const { queue, others, completed, policy, sandboxCaseId, careTasks } = usePage<Props>().props;
    usePoll(8000, { only: ['queue', 'others', 'completed', 'careTasks'] });
    // The visitor's own sandbox case is never hidden behind a collapsed section.
    const sandboxInOthers = sandboxCaseId !== null && others.some((r) => r.id === sandboxCaseId);

    return (
        <AppLayout breadcrumbs={[{ title: t('Worklist'), href: '/worklist' }]}>
            <Head title={t('Worklist')} />
            <div className="flex flex-1 flex-col gap-5 p-4 lg:p-6">
                <header>
                    <h1 className="text-xl font-semibold">{t(':role worklist', { role: auth.user.roleLabel })}</h1>
                    <p className="text-muted-foreground text-sm">
                        {auth.user.institution} · {policy.presetLabel}
                    </p>
                </header>

                <section aria-labelledby="q-mine" className="space-y-2">
                    <SectionTitle id="q-mine" count={queue.length}>
                        {t('Needs your action')}
                    </SectionTitle>
                    <Rows rows={queue} emptyText={t('Nothing needs your action right now.')} sandboxCaseId={sandboxCaseId} />
                </section>

                <CareTasks tasks={careTasks ?? []} />

                <Collapsible id="q-others" title={t('In progress with others')} count={others.length} defaultOpen={sandboxInOthers}>
                    <Rows rows={others} emptyText={t('No other active cases.')} sandboxCaseId={sandboxCaseId} />
                </Collapsible>

                {completed.length > 0 && (
                    <Collapsible id="q-done" title={t('Recently closed')} count={completed.length}>
                        <Rows rows={completed} emptyText="" sandboxCaseId={sandboxCaseId} closed />
                    </Collapsible>
                )}
            </div>
        </AppLayout>
    );
}
