import { FieldLabel, NativeSelect, Panel, Textarea } from '@/components/rc/fields';
import { MarieHeader } from '@/components/rc/marie';
import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    Bot,
    CheckCircle2,
    ChevronRight,
    Circle,
    CircleDot,
    Clock,
    FileSignature,
    History,
    Inbox,
    PenLine,
    Send,
    XCircle,
} from 'lucide-react';
import * as React from 'react';
import { useEffect, useState } from 'react';

import { t } from '@/lib/i18n';
export interface FollowupItemView {
    id: number;
    kind: string;
    kindLabel: string;
    excerpt: string;
    recommendation: string;
    patientMessage: string | null;
    recipient: 'referring_physician' | 'patient' | 'both';
    dueInterval: string | null;
    dueDate: string | null;
    suggestedDueDate: string | null;
    responsibleRole: string | null;
    origin: 'ai' | 'offline_rules' | 'manual';
    aiStatus: string;
    status: string;
    statusLabel: string;
    reportVersion: number | null;
    reportVersionId: number;
    isLatestVersion: boolean;
    approvedAt: string | null;
    communicatedAt: string | null;
    physicianAckAt: string | null;
    patientAckAt: string | null;
    resolvedAt: string | null;
    resolution: string | null;
    reviewNote: string | null;
    amendmentFlag: boolean;
    overdue: boolean;
    caseId?: number;
    caseReference?: string;
    patient?: string;
}

export interface AfterSignData {
    available: boolean;
    canEdit: boolean;
    canAcknowledge: boolean;
    reportStatus: string;
    reports: {
        id: number;
        version: number;
        status: string;
        body: string;
        author: string | null;
        signedAt: string | null;
        createdAt: string | null;
        releasedAt: string | null;
        amendmentReason: string | null;
        extractionStatus: string | null;
        extractionOrigin: string | null;
    }[];
    diff: { added: string[]; removed: string[]; from: number; to: number } | null;
    items: FollowupItemView[];
    templates: { report: string; amendment: string };
    kinds: Record<string, string>;
}

const reportStatus: Record<string, string> = { preliminary: 'preliminary', final: 'final (signed)', amended: 'amended (signed)' };

const recipientLabel = {
    referring_physician: 'Referring physician (demo inbox)',
    patient: 'Patient (portal)',
    both: 'Referring physician + patient',
};
// English source keys, translated where rendered.
const originLabel = { ai: 'Drafted by Marie (AI)', offline_rules: 'Rules draft (no AI)', manual: 'Entered by clinician' };

/** Status chip: text + icon, never color alone. */
const statusIcon: Record<string, typeof Bot> = {
    AWAITING_REVIEW: PenLine,
    APPROVED: CheckCircle2,
    COMMUNICATED: Send,
    ACKNOWLEDGED: Inbox,
    FOLLOW_UP_PENDING: Clock,
    RESOLVED: CheckCircle2,
    REJECTED: XCircle,
    SUPERSEDED: History,
};

const aiStatusLabel: Record<string, string> = {
    extracted: 'Extraction: explicit in the report',
    needs_clarification: 'Extraction: needs clarification',
};

/**
 * The loop for one recommendation. "Acknowledgment" is a read confirmation; only "Follow-up" (resolved) is clinical
 * completion. Each step shows its state with an icon shape and text (screen readers get the state in words), never
 * color alone. Rejected and superseded items have no live loop and show their status chip only.
 */
const LOOP_STEPS = ['Report', 'Recommendation', 'Human review', 'Communication', 'Acknowledgment', 'Follow-up'] as const;
const loopPosition: Record<string, number> = {
    AWAITING_REVIEW: 2,
    APPROVED: 3,
    COMMUNICATED: 4,
    ACKNOWLEDGED: 5,
    FOLLOW_UP_PENDING: 5,
    RESOLVED: 6,
};

function LoopStepper({ status }: { status: string }) {
    const current = loopPosition[status];
    if (current === undefined) return null;
    return (
        <ol aria-label={t('Follow-up loop')} className="mt-2 flex flex-wrap items-center gap-x-1 gap-y-1 text-[11px]">
            {LOOP_STEPS.map((step, i) => {
                const state = i < current ? 'done' : i === current ? 'current' : 'pending';
                const Icon = state === 'done' ? CheckCircle2 : state === 'current' ? CircleDot : Circle;
                return (
                    <li
                        key={step}
                        aria-current={state === 'current' ? 'step' : undefined}
                        className="inline-flex max-w-full min-w-0 items-center gap-1"
                    >
                        {i > 0 && <ChevronRight className="text-muted-foreground size-3" aria-hidden />}
                        <span
                            className={
                                state === 'current'
                                    ? 'text-foreground inline-flex items-center gap-1 rounded-full border border-teal-600 px-1.5 py-0.5 font-semibold'
                                    : state === 'done'
                                      ? 'inline-flex items-center gap-1 text-teal-800 dark:text-teal-300'
                                      : 'text-muted-foreground inline-flex items-center gap-1'
                            }
                        >
                            <Icon className="size-3.5" aria-hidden />
                            {t(step)}
                            <span className="sr-only">
                                ({state === 'done' ? t('step done') : state === 'current' ? t('current step') : t('step not started')})
                            </span>
                        </span>
                    </li>
                );
            })}
        </ol>
    );
}

/** Secondary information on demand: a native disclosure (keyboard and screen-reader friendly). */
function Disclosure({ summary, children }: { summary: string; children: React.ReactNode }) {
    return (
        <details className="group mt-1.5 text-xs">
            <summary className="text-muted-foreground hover:text-foreground focus-visible:ring-ring inline-flex cursor-pointer list-none items-center gap-1 rounded font-medium focus-visible:ring-2 focus-visible:outline-none [&::-webkit-details-marker]:hidden">
                <ChevronRight className="size-3.5 transition-transform group-open:rotate-90" aria-hidden />
                {summary}
            </summary>
            <div className="mt-1 space-y-1 pl-4.5">{children}</div>
        </details>
    );
}

/** Long (translated) action labels wrap on narrow screens instead of overflowing the card. */
const WRAP_BTN = 'h-auto min-h-9 max-w-full whitespace-normal py-1.5 text-left';

function postTo(url: string, data: Record<string, unknown>, setBusy: (b: boolean) => void) {
    setBusy(true);
    router.post(url, data as never, { preserveScroll: true, onFinish: () => setBusy(false) });
}

export function FollowupCard({
    item,
    canEdit,
    canAcknowledge,
    showCase = false,
}: {
    item: FollowupItemView;
    canEdit: boolean;
    canAcknowledge: boolean;
    showCase?: boolean;
}) {
    const [busy, setBusy] = useState(false);
    const [mode, setMode] = useState<'view' | 'approve' | 'reject' | 'resolve'>('view');
    const [recipient, setRecipient] = useState<string>(item.recipient);
    const [recommendation, setRecommendation] = useState(item.recommendation);
    const [patientMessage, setPatientMessage] = useState(item.patientMessage ?? '');
    const [responsible, setResponsible] = useState(item.responsibleRole ?? '');
    const [dueDate, setDueDate] = useState(item.dueDate ?? item.suggestedDueDate ?? '');
    const [note, setNote] = useState('');
    // Back to the summary whenever the server moves the item to another status (e.g. after approving).
    useEffect(() => setMode('view'), [item.status]);
    const url = (t: string) => route('followups.transition', [item.id, t]);
    // Approve / send carry the report version this card was shown with: the server refuses them if it changed meanwhile.
    const seen = { report_version_id: item.reportVersionId, report_version: item.reportVersion };
    const closed = ['RESOLVED', 'REJECTED', 'SUPERSEDED'].includes(item.status);

    const StatusIcon = statusIcon[item.status] ?? Clock;
    const dates = [
        item.approvedAt && t('Approved by a clinician :date', { date: formatDateTime(item.approvedAt) }),
        item.communicatedAt && t('Sent :date', { date: formatDateTime(item.communicatedAt) }),
        item.physicianAckAt && t('Physician acknowledged (simulated) :date', { date: formatDateTime(item.physicianAckAt) }),
        item.patientAckAt && t('Patient acknowledged :date', { date: formatDateTime(item.patientAckAt) }),
        item.resolvedAt && `${t('Resolved :date', { date: formatDateTime(item.resolvedAt) })}: ${item.resolution}`,
    ].filter(Boolean) as string[];
    // Approved wording only: while the item awaits review, the draft is read and edited in "Review & approve".
    const showMessages = item.status !== 'AWAITING_REVIEW' && mode === 'view';

    return (
        <li
            className={`min-w-0 rounded-lg border p-3 text-sm [overflow-wrap:anywhere] ${item.status === 'SUPERSEDED' || item.status === 'REJECTED' ? 'opacity-70' : ''}`}
        >
            <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                <span className="min-w-0 font-semibold">{item.kindLabel}</span>
                <span className="bg-muted inline-flex max-w-full min-w-0 items-center gap-1 rounded px-1.5 py-0.5 text-[11px] font-medium whitespace-normal">
                    <StatusIcon className="size-3 shrink-0" aria-hidden />
                    <span className="min-w-0">{item.statusLabel}</span>
                </span>
                {item.overdue && (
                    <span className="inline-flex max-w-full items-center gap-1 rounded bg-red-700 px-1.5 py-0.5 text-[11px] font-bold text-white">
                        <AlertTriangle className="size-3" aria-hidden /> {t('Overdue')}
                    </span>
                )}
                {showCase && item.caseId && (
                    <a href={route('cases.show', item.caseId)} className="text-brand-teal max-w-full min-w-0 text-[11px] font-medium hover:underline">
                        {item.patient} · {item.caseReference}
                    </a>
                )}
            </div>
            <LoopStepper status={item.status} />
            {item.aiStatus === 'needs_clarification' && (
                <p className="mt-1.5 flex items-center gap-1 text-xs font-medium text-amber-900 dark:text-amber-200">
                    <AlertTriangle className="size-3.5" aria-hidden /> {t('The report is not explicit here: clarify before approving.')}
                </p>
            )}
            {item.amendmentFlag && (
                <p className="mt-1.5 flex items-center gap-1 rounded bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-950 dark:bg-amber-900 dark:text-amber-50">
                    <AlertTriangle className="size-3.5" aria-hidden /> {item.reviewNote}
                </p>
            )}
            <blockquote className="mt-2 border-l-2 border-teal-600 pl-2 text-xs italic">
                <span className="sr-only">{t('Quoted from the signed report:')} </span>
                <span data-i18n-skip>&ldquo;{item.excerpt}&rdquo;</span>
            </blockquote>
            <p className="mt-1.5 text-xs">
                <span className="font-medium">{t('To:')}</span> {t(recipientLabel[item.recipient])}
                {item.dueInterval && (
                    <>
                        {' '}
                        · <span className="font-medium">{t('Interval stated in report:')}</span> {item.dueInterval}
                    </>
                )}
                {item.dueDate && (
                    <>
                        {' '}
                        · <span className="font-medium">{t('Due:')}</span> {item.dueDate}
                    </>
                )}
                {item.responsibleRole && (
                    <>
                        {' '}
                        · <span className="font-medium">{t('Responsible:')}</span> {t(item.responsibleRole)}
                    </>
                )}
            </p>

            {showMessages && (
                <Disclosure summary={t('Messages')}>
                    <p className="whitespace-pre-line">
                        <span className="font-medium">
                            {item.recipient === 'patient' ? t('Communication') : t('Communication to the referring physician')}:
                        </span>{' '}
                        {item.recommendation}
                    </p>
                    {item.patientMessage && (
                        <p>
                            <span className="font-medium">{t('Patient sees:')}</span> {item.patientMessage}
                        </p>
                    )}
                </Disclosure>
            )}
            <Disclosure summary={t('Details')}>
                <p className="inline-flex flex-wrap items-center gap-1">
                    <Bot className="size-3 shrink-0" aria-hidden /> {t(originLabel[item.origin])}
                    {item.reportVersion && <> · {t('report v:version', { version: item.reportVersion })}</>}
                </p>
                {aiStatusLabel[item.aiStatus] && <p>{t(aiStatusLabel[item.aiStatus])}</p>}
                {dates.map((d) => (
                    <p key={d}>{d}</p>
                ))}
                {(item.status === 'REJECTED' || item.status === 'SUPERSEDED') && item.reviewNote && <p>{item.reviewNote}</p>}
            </Disclosure>

            {!closed && mode === 'view' && (
                <div className="mt-2 flex min-w-0 flex-wrap gap-2">
                    {canEdit && item.status === 'AWAITING_REVIEW' && item.isLatestVersion && (
                        <>
                            <Button size="sm" className={WRAP_BTN} onClick={() => setMode('approve')}>
                                {t('Review & approve')}
                            </Button>
                            <Button size="sm" variant="outline" onClick={() => setMode('reject')}>
                                {t('Reject')}
                            </Button>
                        </>
                    )}
                    {canEdit && item.status === 'APPROVED' && (
                        <Button
                            size="sm"
                            className={WRAP_BTN}
                            disabled={busy || !item.isLatestVersion}
                            onClick={() => postTo(url('communicate'), seen, setBusy)}
                        >
                            <Send className="size-3.5" /> {t('Send (in-platform: demo inbox / patient portal)')}
                        </Button>
                    )}
                    {canAcknowledge && item.status === 'COMMUNICATED' && item.recipient !== 'patient' && !item.physicianAckAt && (
                        <Button
                            size="sm"
                            variant="outline"
                            className={WRAP_BTN}
                            disabled={busy}
                            onClick={() => postTo(url('acknowledge-physician'), {}, setBusy)}
                        >
                            <Inbox className="size-3.5" /> {t('Acknowledge as referring physician (simulated)')}
                        </Button>
                    )}
                    {canAcknowledge && ['ACKNOWLEDGED', 'FOLLOW_UP_PENDING'].includes(item.status) && (
                        <Button size="sm" variant="outline" className={WRAP_BTN} onClick={() => setMode('resolve')}>
                            {t('Mark follow-up resolved')}
                        </Button>
                    )}
                </div>
            )}
            {!closed && mode === 'view' && canEdit && item.status === 'APPROVED' && item.recipient !== 'patient' && (
                <p className="text-muted-foreground mt-1 text-xs">
                    {t(
                        "Demo inbox: in a real deployment this message would be delivered through the institution's existing systems (for example the EHR in-basket), after integration and validation.",
                    )}
                </p>
            )}

            {mode === 'approve' && (
                <div className="bg-muted/40 mt-2 space-y-2 rounded-lg border p-2">
                    <FieldLabel htmlFor={`rcp-${item.id}`}>{t('Recipient')}</FieldLabel>
                    <NativeSelect id={`rcp-${item.id}`} value={recipient} onChange={(e) => setRecipient(e.target.value)}>
                        {Object.entries(recipientLabel).map(([v, l]) => (
                            <option key={v} value={v}>
                                {t(l)}
                            </option>
                        ))}
                    </NativeSelect>
                    <FieldLabel htmlFor={`rec-${item.id}`} hint={t('edit freely; nothing is sent until you press Send')}>
                        {t('Communication to the referring physician')}
                    </FieldLabel>
                    <Textarea id={`rec-${item.id}`} rows={3} value={recommendation} onChange={(e) => setRecommendation(e.target.value)} />
                    {recipient !== 'referring_physician' && (
                        <>
                            <FieldLabel htmlFor={`pm-${item.id}`} hint={t('plain language, from the signed report only')}>
                                {t('Message the patient will see')}
                            </FieldLabel>
                            <Textarea id={`pm-${item.id}`} rows={2} value={patientMessage} onChange={(e) => setPatientMessage(e.target.value)} />
                        </>
                    )}
                    <div className="grid gap-2 sm:grid-cols-2">
                        <div>
                            <FieldLabel htmlFor={`resp-${item.id}`}>{t('Follow-up responsibility')}</FieldLabel>
                            <NativeSelect id={`resp-${item.id}`} value={responsible} onChange={(e) => setResponsible(e.target.value)}>
                                <option value="">{t('Choose…')}</option>
                                {/* Stored values stay in English (identifiers); only the labels are translated. */}
                                <option value="Referring physician">{t('Referring physician')}</option>
                                <option value="Radiology nurse navigator">{t('Radiology nurse navigator')}</option>
                                <option value="Radiologist">{t('Radiologist')}</option>
                            </NativeSelect>
                        </div>
                        <div>
                            <FieldLabel
                                htmlFor={`due-${item.id}`}
                                hint={item.dueInterval ? t('from ":interval"', { interval: item.dueInterval }) : t('only if the report states one')}
                            >
                                {t('Due date')}
                            </FieldLabel>
                            <Input id={`due-${item.id}`} type="date" value={dueDate} onChange={(e) => setDueDate(e.target.value)} />
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            className={WRAP_BTN}
                            disabled={
                                busy || !recommendation.trim() || !responsible || (recipient !== 'referring_physician' && !patientMessage.trim())
                            }
                            onClick={() =>
                                postTo(
                                    url('approve'),
                                    {
                                        recipient,
                                        recommendation,
                                        patient_message: patientMessage,
                                        responsible_role: responsible,
                                        due_date: dueDate || null,
                                        ...seen,
                                    },
                                    setBusy,
                                )
                            }
                        >
                            {t('Approve (not sent yet)')}
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setMode('view')}>
                            {t('Cancel')}
                        </Button>
                    </div>
                </div>
            )}
            {(mode === 'reject' || mode === 'resolve') && (
                <div className="bg-muted/40 mt-2 space-y-2 rounded-lg border p-2">
                    <FieldLabel htmlFor={`n-${item.id}`} hint={t('required')}>
                        {mode === 'reject' ? t('Why is this not actionable?') : t('How was the follow-up resolved?')}
                    </FieldLabel>
                    <Textarea id={`n-${item.id}`} rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
                    <div className="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            className={WRAP_BTN}
                            disabled={busy || !note.trim()}
                            onClick={() => postTo(url(mode), mode === 'reject' ? { reason: note } : { resolution: note }, setBusy)}
                        >
                            {mode === 'reject' ? t('Reject item') : t('Mark resolved')}
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setMode('view')}>
                            {t('Cancel')}
                        </Button>
                    </div>
                </div>
            )}
        </li>
    );
}

export function AfterSignPanel({ caseId, data }: { caseId: number; data: AfterSignData }) {
    const isRadiologist = (usePage().props as { auth?: { user?: { role?: string } } }).auth?.user?.role === 'radiologist';
    const latest = data.reports[data.reports.length - 1] ?? null;
    const signed = !!latest && ['final', 'amended'].includes(latest.status);
    // The report version on screen, sent with release / "no follow-up" so the server can refuse the action (409) if
    // another professional changed the report meanwhile — never act on an unseen version.
    const seen = { report_version_id: latest?.id ?? null, report_version: latest?.version ?? null };
    // Text editors (save / sign / amend) send the version the text was STARTED from: the page polls, so the version on
    // screen can change under a draft. After any response (e.g. a 409 with the warning) the base becomes the version
    // now shown, so the next click is a conscious decision on the latest report.
    const [editBase, setEditBase] = useState(seen);
    const [rebase, setRebase] = useState(0);
    // eslint-disable-next-line react-hooks/exhaustive-deps
    useEffect(() => setEditBase(seen), [rebase]);
    const postEdit = (url: string, data: Record<string, unknown>) => {
        setBusy(true);
        router.post(url, { ...data, ...editBase } as never, {
            preserveScroll: true,
            onFinish: () => {
                setBusy(false);
                setRebase((n) => n + 1);
            },
        });
    };
    const [busy, setBusy] = useState(false);
    const [body, setBody] = useState(latest && !signed ? latest.body : '');
    const [amending, setAmending] = useState(false);
    const [reason, setReason] = useState('');
    const [adding, setAdding] = useState(false);
    const [manual, setManual] = useState({ kind: 'follow_up_imaging', excerpt: '', recommendation: '', recipient: 'referring_physician' });
    const [showVersions, setShowVersions] = useState(false);

    if (!data.available && data.reports.length === 0) return null;
    const active = data.items.filter((i) => !['SUPERSEDED', 'REJECTED'].includes(i.status));
    const inactive = data.items.filter((i) => ['SUPERSEDED', 'REJECTED'].includes(i.status));

    return (
        <Panel
            title={t('AfterSign — report and follow-up loop')}
            id="aftersign-h"
            actions={
                <span className="text-muted-foreground min-w-0 text-xs">
                    {t('Synthetic reports · in-platform communication only · AI drafts, clinicians decide')}
                </span>
            }
        >
            <div className="space-y-4">
                <section aria-label={t('Report')}>
                    <p className="flex min-w-0 flex-wrap items-center gap-2 text-sm [overflow-wrap:anywhere]">
                        <FileSignature className="size-4 shrink-0 text-teal-700" aria-hidden />
                        <span className="font-semibold">{t('Report:')}</span>
                        {latest ? (
                            <>
                                v{latest.version} {t(reportStatus[latest.status] ?? latest.status)} {latest.author && `· ${latest.author}`} ·{' '}
                                {formatDateTime(latest.signedAt ?? latest.createdAt)}
                                {latest.releasedAt ? ` · ${t('released to patient')}` : signed ? ` · ${t('not released to patient')}` : ''}
                            </>
                        ) : (
                            t('pending')
                        )}
                    </p>
                    {latest && (
                        <pre className="bg-muted/40 mt-2 max-h-56 overflow-auto rounded-md border p-2 text-xs whitespace-pre-wrap">{latest.body}</pre>
                    )}
                    {latest?.amendmentReason && (
                        <p className="mt-1 text-xs">
                            <span className="font-medium">{t('Amendment reason:')}</span> {latest.amendmentReason}
                        </p>
                    )}
                    {data.reports.length > 1 && (
                        <button
                            type="button"
                            className="text-brand-teal mt-1 text-xs underline"
                            onClick={() => setShowVersions((v) => !v)}
                            aria-expanded={showVersions}
                        >
                            {showVersions
                                ? t('Hide earlier versions (:count, preserved)', { count: data.reports.length - 1 })
                                : t('Show earlier versions (:count, preserved)', { count: data.reports.length - 1 })}
                        </button>
                    )}
                    {showVersions &&
                        data.reports.slice(0, -1).map((r) => (
                            <details key={r.id} className="mt-1 text-xs">
                                <summary>
                                    v{r.version} {t(reportStatus[r.status] ?? r.status)} · {r.author} · {formatDateTime(r.signedAt ?? r.createdAt)}
                                </summary>
                                <pre className="bg-muted/30 mt-1 rounded border p-2 whitespace-pre-wrap">{r.body}</pre>
                            </details>
                        ))}

                    {data.diff && (
                        <div className="mt-2 rounded-md border border-amber-400 bg-amber-50 p-2 text-xs dark:bg-amber-950/40">
                            <p className="font-semibold">
                                {t('Changes v:from → v:to (review for actionable impact)', { from: data.diff.from, to: data.diff.to })}
                            </p>
                            {data.diff.removed.map((s, i) => (
                                <p key={`r${i}`} className="text-red-800 line-through dark:text-red-300">
                                    − {s}
                                </p>
                            ))}
                            {data.diff.added.map((s, i) => (
                                <p key={`a${i}`} className="text-teal-900 dark:text-teal-200">
                                    + {s}
                                </p>
                            ))}
                        </div>
                    )}

                    {data.canEdit && data.available && !signed && (
                        <div className="mt-2 space-y-2">
                            <div className="flex items-center justify-between gap-2">
                                <FieldLabel htmlFor="report-body">{t('Report text (synthetic)')}</FieldLabel>
                                <button type="button" className="text-brand-teal text-xs underline" onClick={() => setBody(data.templates.report)}>
                                    {t('Insert synthetic demo report')}
                                </button>
                            </div>
                            <Textarea id="report-body" rows={6} value={body} onChange={(e) => setBody(e.target.value)} />
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy || !body.trim()}
                                    onClick={() => postEdit(route('reports.save', caseId), { body, status: 'preliminary' })}
                                >
                                    {t('Save preliminary')}
                                </Button>
                                <Button
                                    size="sm"
                                    disabled={busy || !body.trim()}
                                    onClick={() => postEdit(route('reports.save', caseId), { body, status: 'final' })}
                                >
                                    {t('Sign final report (simulated)')}
                                </Button>
                            </div>
                            <p className="text-muted-foreground text-xs">
                                {t('Signing runs a draft extraction of explicit recommendations. Nothing is sent without your approval.')}
                            </p>
                        </div>
                    )}
                    {data.canEdit && signed && (
                        <div className="mt-2 flex flex-wrap gap-2">
                            {!latest.releasedAt && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    className={WRAP_BTN}
                                    disabled={busy}
                                    onClick={() => postTo(route('reports.release', caseId), seen, setBusy)}
                                >
                                    {t('Release signed report to patient portal')}
                                </Button>
                            )}
                            <Button
                                size="sm"
                                variant="outline"
                                className={WRAP_BTN}
                                disabled={busy}
                                onClick={() => postTo(route('reports.extract', caseId), {}, setBusy)}
                            >
                                <Bot className="size-3.5" /> {t('Re-run draft extraction')}
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    setAmending((v) => !v);
                                    setEditBase(seen);
                                    setBody(latest.body);
                                }}
                            >
                                {t('Amend report')}
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                className={WRAP_BTN}
                                onClick={() => {
                                    setAdding((v) => !v);
                                    // The draft is bound to the signed version on screen when the form was opened.
                                    setEditBase(seen);
                                }}
                            >
                                {t('Add follow-up item manually')}
                            </Button>
                        </div>
                    )}
                    {amending && signed && (
                        <div className="mt-2 space-y-2 rounded-lg border p-2">
                            <div className="flex items-center justify-between gap-2">
                                <FieldLabel htmlFor="amend-body">
                                    {t('Amended report text (v:version is preserved)', { version: latest.version })}
                                </FieldLabel>
                                <button type="button" className="text-brand-teal text-xs underline" onClick={() => setBody(data.templates.amendment)}>
                                    {t('Insert synthetic amendment')}
                                </button>
                            </div>
                            <Textarea id="amend-body" rows={6} value={body} onChange={(e) => setBody(e.target.value)} />
                            <FieldLabel htmlFor="amend-reason" hint={t('required')}>
                                {t('Reason for amendment')}
                            </FieldLabel>
                            <Textarea id="amend-reason" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
                            <Button
                                size="sm"
                                disabled={busy || !body.trim() || !reason.trim()}
                                onClick={() => postEdit(route('reports.amend', caseId), { body, reason })}
                            >
                                {t('Sign amendment (simulated)')}
                            </Button>
                        </div>
                    )}
                    {adding && signed && (
                        <div className="mt-2 space-y-2 rounded-lg border p-2">
                            <FieldLabel htmlFor="m-kind">{t('Type')}</FieldLabel>
                            <NativeSelect id="m-kind" value={manual.kind} onChange={(e) => setManual({ ...manual, kind: e.target.value })}>
                                {Object.entries(data.kinds)
                                    .filter(([k]) => k !== 'amendment')
                                    .map(([k, l]) => (
                                        <option key={k} value={k}>
                                            {l}
                                        </option>
                                    ))}
                            </NativeSelect>
                            <FieldLabel htmlFor="m-excerpt" hint={t('copy exactly from the signed report')}>
                                {t('Supporting excerpt')}
                            </FieldLabel>
                            <Textarea
                                id="m-excerpt"
                                rows={2}
                                value={manual.excerpt}
                                onChange={(e) => setManual({ ...manual, excerpt: e.target.value })}
                            />
                            <FieldLabel htmlFor="m-rec">{t('Communication')}</FieldLabel>
                            <Textarea
                                id="m-rec"
                                rows={2}
                                value={manual.recommendation}
                                onChange={(e) => setManual({ ...manual, recommendation: e.target.value })}
                            />
                            <FieldLabel htmlFor="m-rcp">{t('Recipient')}</FieldLabel>
                            <NativeSelect id="m-rcp" value={manual.recipient} onChange={(e) => setManual({ ...manual, recipient: e.target.value })}>
                                {Object.entries(recipientLabel).map(([v, l]) => (
                                    <option key={v} value={v}>
                                        {t(l)}
                                    </option>
                                ))}
                            </NativeSelect>
                            <Button
                                size="sm"
                                disabled={busy || !manual.recommendation.trim()}
                                onClick={() => postEdit(route('followups.create', caseId), manual)}
                            >
                                {t('Add as draft')}
                            </Button>
                        </div>
                    )}
                </section>

                {signed && (
                    <section aria-label={t('Actionable recommendations')}>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <p className="text-sm font-semibold">{t('Actionable recommendations')}</p>
                            <MarieHeader context="aftersign" size={24} />
                        </div>
                        {latest.extractionStatus && (
                            <Disclosure summary={t('How these drafts were made')}>
                                <p className="text-muted-foreground">
                                    {t(
                                        'Draft extraction on v:version: :status (:origin). Every item quotes the report; intervals appear only when the report states them. A clinician approves every communication.',
                                        {
                                            version: latest.version,
                                            status: t(latest.extractionStatus.replace('_', ' ')),
                                            origin:
                                                latest.extractionOrigin === 'ai'
                                                    ? t('Marie (AI), validated against the report text')
                                                    : t('deterministic rules, no AI'),
                                        },
                                    )}
                                </p>
                            </Disclosure>
                        )}
                        {active.length === 0 && (
                            <p className="text-muted-foreground mt-1 text-sm">
                                {t('No open items. Add one manually if the report needs follow-up.')}{' '}
                                {isRadiologist && (
                                    <button
                                        type="button"
                                        className="text-brand-teal underline dark:text-teal-300"
                                        onClick={() => router.post(route('followups.none', caseId), seen, { preserveScroll: true })}
                                    >
                                        {t('I reviewed the signed report: no follow-up is needed')}
                                    </button>
                                )}
                            </p>
                        )}
                        <ul className="mt-2 space-y-2">
                            {active.map((i) => (
                                <FollowupCard key={i.id} item={i} canEdit={data.canEdit} canAcknowledge={data.canAcknowledge} />
                            ))}
                        </ul>
                        {inactive.length > 0 && (
                            <details className="mt-2 text-xs">
                                <summary>{t('Superseded or rejected (:count, kept for audit)', { count: inactive.length })}</summary>
                                <ul className="mt-2 space-y-2">
                                    {inactive.map((i) => (
                                        <FollowupCard key={i.id} item={i} canEdit={false} canAcknowledge={false} />
                                    ))}
                                </ul>
                            </details>
                        )}
                    </section>
                )}
            </div>
        </Panel>
    );
}
