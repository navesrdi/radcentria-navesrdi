import { FieldLabel, NativeSelect, Panel, Textarea } from '@/components/rc/fields';
import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { router } from '@inertiajs/react';
import { AlertTriangle, Bot, FileSignature, Inbox, Send } from 'lucide-react';
import { useEffect, useState } from 'react';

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

const recipientLabel = {
    referring_physician: 'Referring physician (demo inbox)',
    patient: 'Patient (portal)',
    both: 'Referring physician + patient',
};
const originLabel = { ai: 'AI draft', offline_rules: 'Rules draft (no AI)', manual: 'Entered by clinician' };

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
    const closed = ['RESOLVED', 'REJECTED', 'SUPERSEDED'].includes(item.status);

    return (
        <li className={`rounded-lg border p-3 text-sm ${item.status === 'SUPERSEDED' || item.status === 'REJECTED' ? 'opacity-70' : ''}`}>
            <div className="flex flex-wrap items-center gap-1.5">
                <span className="font-semibold">{item.kindLabel}</span>
                <span className="rounded bg-neutral-100 px-1.5 py-0.5 text-[11px] font-medium dark:bg-neutral-800">{item.statusLabel}</span>
                <span className="inline-flex items-center gap-0.5 text-[11px] text-neutral-600 dark:text-neutral-300">
                    <Bot className="size-3" aria-hidden /> {originLabel[item.origin]}
                </span>
                {item.reportVersion && <span className="text-muted-foreground text-[11px]">· report v{item.reportVersion}</span>}
                {showCase && item.caseId && (
                    <a href={route('cases.show', item.caseId)} className="text-brand-teal text-[11px] font-medium hover:underline">
                        · {item.patient} · {item.caseReference}
                    </a>
                )}
                {item.overdue && <span className="rounded bg-red-700 px-1.5 py-0.5 text-[11px] font-bold text-white">Overdue</span>}
            </div>
            {item.aiStatus === 'needs_clarification' && (
                <p className="mt-1 flex items-center gap-1 text-xs font-medium text-amber-900 dark:text-amber-200">
                    <AlertTriangle className="size-3.5" aria-hidden /> The report is not explicit here: clarify before approving.
                </p>
            )}
            {item.amendmentFlag && (
                <p className="mt-1 flex items-center gap-1 rounded bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-950 dark:bg-amber-900 dark:text-amber-50">
                    <AlertTriangle className="size-3.5" aria-hidden /> {item.reviewNote}
                </p>
            )}
            <blockquote className="mt-1.5 border-l-2 border-teal-600 pl-2 text-xs italic">&ldquo;{item.excerpt}&rdquo;</blockquote>
            <p className="mt-1.5 text-xs">
                <span className="font-medium">To:</span> {recipientLabel[item.recipient]}
                {item.dueInterval && (
                    <>
                        {' '}
                        · <span className="font-medium">Interval stated in report:</span> {item.dueInterval}
                    </>
                )}
                {item.dueDate && (
                    <>
                        {' '}
                        · <span className="font-medium">Due:</span> {item.dueDate}
                    </>
                )}
                {item.responsibleRole && (
                    <>
                        {' '}
                        · <span className="font-medium">Responsible:</span> {item.responsibleRole}
                    </>
                )}
            </p>
            {item.status !== 'AWAITING_REVIEW' && <p className="mt-1 text-xs whitespace-pre-line">{item.recommendation}</p>}
            {item.patientMessage && item.status !== 'AWAITING_REVIEW' && (
                <p className="text-muted-foreground mt-1 text-xs">
                    <span className="font-medium">Patient sees:</span> {item.patientMessage}
                </p>
            )}
            <p className="text-muted-foreground mt-1 text-[11px]">
                {item.approvedAt && `Approved ${formatDateTime(item.approvedAt)}`}
                {item.communicatedAt && ` · Sent ${formatDateTime(item.communicatedAt)}`}
                {item.physicianAckAt && ` · Physician acknowledged (simulated) ${formatDateTime(item.physicianAckAt)}`}
                {item.patientAckAt && ` · Patient acknowledged ${formatDateTime(item.patientAckAt)}`}
                {item.resolvedAt && ` · Resolved ${formatDateTime(item.resolvedAt)}: ${item.resolution}`}
                {(item.status === 'REJECTED' || item.status === 'SUPERSEDED') && item.reviewNote && ` ${item.reviewNote}`}
            </p>

            {!closed && mode === 'view' && (
                <div className="mt-2 flex flex-wrap gap-2">
                    {canEdit && item.status === 'AWAITING_REVIEW' && item.isLatestVersion && (
                        <>
                            <Button size="sm" onClick={() => setMode('approve')}>
                                Review & approve
                            </Button>
                            <Button size="sm" variant="outline" onClick={() => setMode('reject')}>
                                Reject
                            </Button>
                        </>
                    )}
                    {canEdit && item.status === 'APPROVED' && (
                        <Button size="sm" disabled={busy || !item.isLatestVersion} onClick={() => postTo(url('communicate'), {}, setBusy)}>
                            <Send className="size-3.5" /> Send (in-platform: demo inbox / patient portal)
                        </Button>
                    )}
                    {canAcknowledge && item.status === 'COMMUNICATED' && item.recipient !== 'patient' && !item.physicianAckAt && (
                        <Button size="sm" variant="outline" disabled={busy} onClick={() => postTo(url('acknowledge-physician'), {}, setBusy)}>
                            <Inbox className="size-3.5" /> Acknowledge as referring physician (simulated)
                        </Button>
                    )}
                    {canAcknowledge && ['ACKNOWLEDGED', 'FOLLOW_UP_PENDING'].includes(item.status) && (
                        <Button size="sm" variant="outline" onClick={() => setMode('resolve')}>
                            Mark follow-up resolved
                        </Button>
                    )}
                </div>
            )}

            {mode === 'approve' && (
                <div className="bg-muted/40 mt-2 space-y-2 rounded-lg border p-2">
                    <FieldLabel htmlFor={`rcp-${item.id}`}>Recipient</FieldLabel>
                    <NativeSelect id={`rcp-${item.id}`} value={recipient} onChange={(e) => setRecipient(e.target.value)}>
                        {Object.entries(recipientLabel).map(([v, l]) => (
                            <option key={v} value={v}>
                                {l}
                            </option>
                        ))}
                    </NativeSelect>
                    <FieldLabel htmlFor={`rec-${item.id}`} hint="edit freely; nothing is sent until you press Send">
                        Communication to the referring physician
                    </FieldLabel>
                    <Textarea id={`rec-${item.id}`} rows={3} value={recommendation} onChange={(e) => setRecommendation(e.target.value)} />
                    {recipient !== 'referring_physician' && (
                        <>
                            <FieldLabel htmlFor={`pm-${item.id}`} hint="plain language, from the signed report only">
                                Message the patient will see
                            </FieldLabel>
                            <Textarea id={`pm-${item.id}`} rows={2} value={patientMessage} onChange={(e) => setPatientMessage(e.target.value)} />
                        </>
                    )}
                    <div className="grid gap-2 sm:grid-cols-2">
                        <div>
                            <FieldLabel htmlFor={`resp-${item.id}`}>Follow-up responsibility</FieldLabel>
                            <NativeSelect id={`resp-${item.id}`} value={responsible} onChange={(e) => setResponsible(e.target.value)}>
                                <option value="">Choose…</option>
                                <option value="Referring physician">Referring physician</option>
                                <option value="Radiology nurse navigator">Radiology nurse navigator</option>
                                <option value="Radiologist">Radiologist</option>
                            </NativeSelect>
                        </div>
                        <div>
                            <FieldLabel
                                htmlFor={`due-${item.id}`}
                                hint={item.dueInterval ? `from "${item.dueInterval}"` : 'only if the report states one'}
                            >
                                Due date
                            </FieldLabel>
                            <Input id={`due-${item.id}`} type="date" value={dueDate} onChange={(e) => setDueDate(e.target.value)} />
                        </div>
                    </div>
                    <div className="flex gap-2">
                        <Button
                            size="sm"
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
                                    },
                                    setBusy,
                                )
                            }
                        >
                            Approve (not sent yet)
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setMode('view')}>
                            Cancel
                        </Button>
                    </div>
                </div>
            )}
            {(mode === 'reject' || mode === 'resolve') && (
                <div className="bg-muted/40 mt-2 space-y-2 rounded-lg border p-2">
                    <FieldLabel htmlFor={`n-${item.id}`} hint="required">
                        {mode === 'reject' ? 'Why is this not actionable?' : 'How was the follow-up resolved?'}
                    </FieldLabel>
                    <Textarea id={`n-${item.id}`} rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
                    <div className="flex gap-2">
                        <Button
                            size="sm"
                            disabled={busy || !note.trim()}
                            onClick={() => postTo(url(mode), mode === 'reject' ? { reason: note } : { resolution: note }, setBusy)}
                        >
                            {mode === 'reject' ? 'Reject item' : 'Mark resolved'}
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setMode('view')}>
                            Cancel
                        </Button>
                    </div>
                </div>
            )}
        </li>
    );
}

export function AfterSignPanel({ caseId, data }: { caseId: number; data: AfterSignData }) {
    const latest = data.reports[data.reports.length - 1] ?? null;
    const signed = !!latest && ['final', 'amended'].includes(latest.status);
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
            title="AfterSign — report and follow-up loop"
            id="aftersign-h"
            actions={
                <span className="text-muted-foreground text-xs">
                    Synthetic reports · in-platform communication only · AI drafts, clinicians decide
                </span>
            }
        >
            <div className="space-y-4">
                <section aria-label="Report">
                    <p className="flex flex-wrap items-center gap-2 text-sm">
                        <FileSignature className="size-4 text-teal-700" aria-hidden />
                        <span className="font-semibold">Report:</span>
                        {latest ? (
                            <>
                                v{latest.version} {latest.status} {latest.author && `· ${latest.author}`} ·{' '}
                                {formatDateTime(latest.signedAt ?? latest.createdAt)}
                                {latest.releasedAt ? ' · released to patient' : signed ? ' · not released to patient' : ''}
                            </>
                        ) : (
                            'pending'
                        )}
                    </p>
                    {latest && (
                        <pre className="bg-muted/40 mt-2 max-h-56 overflow-auto rounded-md border p-2 text-xs whitespace-pre-wrap">{latest.body}</pre>
                    )}
                    {latest?.amendmentReason && (
                        <p className="mt-1 text-xs">
                            <span className="font-medium">Amendment reason:</span> {latest.amendmentReason}
                        </p>
                    )}
                    {data.reports.length > 1 && (
                        <button
                            type="button"
                            className="text-brand-teal mt-1 text-xs underline"
                            onClick={() => setShowVersions((v) => !v)}
                            aria-expanded={showVersions}
                        >
                            {showVersions ? 'Hide' : 'Show'} earlier versions ({data.reports.length - 1}, preserved)
                        </button>
                    )}
                    {showVersions &&
                        data.reports.slice(0, -1).map((r) => (
                            <details key={r.id} className="mt-1 text-xs">
                                <summary>
                                    v{r.version} {r.status} · {r.author} · {formatDateTime(r.signedAt ?? r.createdAt)}
                                </summary>
                                <pre className="bg-muted/30 mt-1 rounded border p-2 whitespace-pre-wrap">{r.body}</pre>
                            </details>
                        ))}

                    {data.diff && (
                        <div className="mt-2 rounded-md border border-amber-400 bg-amber-50 p-2 text-xs dark:bg-amber-950/40">
                            <p className="font-semibold">
                                Changes v{data.diff.from} → v{data.diff.to} (review for actionable impact)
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
                                <FieldLabel htmlFor="report-body">Report text (synthetic)</FieldLabel>
                                <button type="button" className="text-brand-teal text-xs underline" onClick={() => setBody(data.templates.report)}>
                                    Insert synthetic demo report
                                </button>
                            </div>
                            <Textarea id="report-body" rows={6} value={body} onChange={(e) => setBody(e.target.value)} />
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy || !body.trim()}
                                    onClick={() => postTo(route('reports.save', caseId), { body, status: 'preliminary' }, setBusy)}
                                >
                                    Save preliminary
                                </Button>
                                <Button
                                    size="sm"
                                    disabled={busy || !body.trim()}
                                    onClick={() => postTo(route('reports.save', caseId), { body, status: 'final' }, setBusy)}
                                >
                                    Sign final report (simulated)
                                </Button>
                            </div>
                            <p className="text-muted-foreground text-xs">
                                Signing runs a draft extraction of explicit recommendations. Nothing is sent without your approval.
                            </p>
                        </div>
                    )}
                    {data.canEdit && signed && (
                        <div className="mt-2 flex flex-wrap gap-2">
                            {!latest.releasedAt && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => postTo(route('reports.release', caseId), {}, setBusy)}
                                >
                                    Release signed report to patient portal
                                </Button>
                            )}
                            <Button size="sm" variant="outline" disabled={busy} onClick={() => postTo(route('reports.extract', caseId), {}, setBusy)}>
                                <Bot className="size-3.5" /> Re-run draft extraction
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    setAmending((v) => !v);
                                    setBody(latest.body);
                                }}
                            >
                                Amend report
                            </Button>
                            <Button size="sm" variant="outline" onClick={() => setAdding((v) => !v)}>
                                Add follow-up item manually
                            </Button>
                        </div>
                    )}
                    {amending && signed && (
                        <div className="mt-2 space-y-2 rounded-lg border p-2">
                            <div className="flex items-center justify-between gap-2">
                                <FieldLabel htmlFor="amend-body">Amended report text (v{latest.version} is preserved)</FieldLabel>
                                <button type="button" className="text-brand-teal text-xs underline" onClick={() => setBody(data.templates.amendment)}>
                                    Insert synthetic amendment
                                </button>
                            </div>
                            <Textarea id="amend-body" rows={6} value={body} onChange={(e) => setBody(e.target.value)} />
                            <FieldLabel htmlFor="amend-reason" hint="required">
                                Reason for amendment
                            </FieldLabel>
                            <Textarea id="amend-reason" rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
                            <Button
                                size="sm"
                                disabled={busy || !body.trim() || !reason.trim()}
                                onClick={() => postTo(route('reports.amend', caseId), { body, reason }, setBusy)}
                            >
                                Sign amendment (simulated)
                            </Button>
                        </div>
                    )}
                    {adding && signed && (
                        <div className="mt-2 space-y-2 rounded-lg border p-2">
                            <FieldLabel htmlFor="m-kind">Type</FieldLabel>
                            <NativeSelect id="m-kind" value={manual.kind} onChange={(e) => setManual({ ...manual, kind: e.target.value })}>
                                {Object.entries(data.kinds)
                                    .filter(([k]) => k !== 'amendment')
                                    .map(([k, l]) => (
                                        <option key={k} value={k}>
                                            {l}
                                        </option>
                                    ))}
                            </NativeSelect>
                            <FieldLabel htmlFor="m-excerpt" hint="copy exactly from the signed report">
                                Supporting excerpt
                            </FieldLabel>
                            <Textarea
                                id="m-excerpt"
                                rows={2}
                                value={manual.excerpt}
                                onChange={(e) => setManual({ ...manual, excerpt: e.target.value })}
                            />
                            <FieldLabel htmlFor="m-rec">Communication</FieldLabel>
                            <Textarea
                                id="m-rec"
                                rows={2}
                                value={manual.recommendation}
                                onChange={(e) => setManual({ ...manual, recommendation: e.target.value })}
                            />
                            <FieldLabel htmlFor="m-rcp">Recipient</FieldLabel>
                            <NativeSelect id="m-rcp" value={manual.recipient} onChange={(e) => setManual({ ...manual, recipient: e.target.value })}>
                                {Object.entries(recipientLabel).map(([v, l]) => (
                                    <option key={v} value={v}>
                                        {l}
                                    </option>
                                ))}
                            </NativeSelect>
                            <Button
                                size="sm"
                                disabled={busy || !manual.recommendation.trim()}
                                onClick={() => postTo(route('followups.create', caseId), manual, setBusy)}
                            >
                                Add as draft
                            </Button>
                        </div>
                    )}
                </section>

                {signed && (
                    <section aria-label="Actionable recommendations">
                        <p className="text-sm font-semibold">Actionable recommendations</p>
                        {latest.extractionStatus && (
                            <p className="text-muted-foreground text-xs">
                                Draft extraction on v{latest.version}: {latest.extractionStatus.replace('_', ' ')} (
                                {latest.extractionOrigin === 'ai' ? 'AI, validated against the report text' : 'deterministic rules, no AI'}). Every
                                item quotes the report; intervals appear only when the report states them.
                            </p>
                        )}
                        {active.length === 0 && (
                            <p className="text-muted-foreground mt-1 text-sm">No open items. Add one manually if the report needs follow-up.</p>
                        )}
                        <ul className="mt-2 space-y-2">
                            {active.map((i) => (
                                <FollowupCard key={i.id} item={i} canEdit={data.canEdit} canAcknowledge={data.canAcknowledge} />
                            ))}
                        </ul>
                        {inactive.length > 0 && (
                            <details className="mt-2 text-xs">
                                <summary>Superseded or rejected ({inactive.length}, kept for audit)</summary>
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
