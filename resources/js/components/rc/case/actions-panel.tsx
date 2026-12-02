import { FieldLabel, NativeSelect, Panel, Textarea } from '@/components/rc/fields';
import { MarieAvatar } from '@/components/rc/marie';
import { Button } from '@/components/ui/button';
import { type EvidenceCard, type Protocol, type WorkflowAction } from '@/types/case';
import { router } from '@inertiajs/react';
import { Ban, Loader2, Lock } from 'lucide-react';
import { useEffect, useState } from 'react';

import { t } from '@/lib/i18n';
interface Props {
    caseId: number;
    /** The version the user is working from (not silently replaced by polling). */
    version: number;
    /** True while someone else's changes are waiting for review: submissions are paused. */
    locked?: boolean;
    actions: WorkflowAction[];
    protocols: Protocol[];
    currentProtocolId: number | null;
    evidence: EvidenceCard[];
    reviewable?: { key: string; ruleId: string; message: string }[];
    role: string;
    escalationDraft?: { reason: string; question: string; agentRunId: number | null } | null;
    onRequestDraft?: () => void;
    drafting?: boolean;
    /** Marie's recommended protocol, adopted only when the user clicks "Use this protocol" (nonce = each click). */
    suggestion?: { id: number; nonce: number } | null;
}

function post(caseId: number, action: string, data: Record<string, unknown>, setBusy: (b: boolean) => void, onSuccess?: () => void) {
    setBusy(true);
    router.post(route('cases.action', [caseId, action]), data as never, { preserveScroll: true, onFinish: () => setBusy(false), onSuccess });
}

function EvidencePicker({ evidence, value, onChange }: { evidence: EvidenceCard[]; value: string[]; onChange: (v: string[]) => void }) {
    return (
        <fieldset>
            <legend className="mb-1 text-xs font-medium">
                {t('Sources you reviewed (tick only what you actually consulted; curated catalog only)')}
            </legend>
            <div className="max-h-44 space-y-2 overflow-auto rounded-md border p-2">
                {evidence.map((e) => (
                    <label key={e.id} className="flex items-start gap-2 text-xs">
                        <input
                            type="checkbox"
                            className="mt-0.5 size-5 shrink-0"
                            checked={value.includes(e.id)}
                            onChange={(ev) => onChange(ev.target.checked ? [...value, e.id] : value.filter((x) => x !== e.id))}
                        />
                        <span>
                            <span lang="en">{e.title}</span>{' '}
                            {e.relevant && <span className="font-medium text-teal-800 dark:text-teal-300">{t('(suggested by the rules)')}</span>}
                        </span>
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

function ActionForm({ a, props }: { a: WorkflowAction; props: Props }) {
    const { caseId, version, protocols, currentProtocolId, evidence, role, escalationDraft, onRequestDraft, drafting, locked } = props;
    const reviewable = props.reviewable ?? [];
    const [reviewed, setReviewed] = useState<string[]>([]);
    const [busyState, setBusy] = useState(false);
    // A locked panel behaves like a busy one: nothing can be submitted against unseen changes.
    const busy = busyState || !!locked;
    const [reason, setReason] = useState('');
    const [question, setQuestion] = useState('');
    const [note, setNote] = useState('');
    const [protocolId, setProtocolId] = useState<string>(currentProtocolId ? String(currentProtocolId) : '');
    // No clinical decision is preselected.
    const [decision, setDecision] = useState('');
    // Suggested sources are shown, never pre-ticked: only references the clinician actually reviewed are recorded.
    const [evidenceIds, setEvidenceIds] = useState<string[]>([]);
    const [agentRunId, setAgentRunId] = useState<number | null>(null);
    // Fills only the protocol field; the decision itself is never preselected.
    useEffect(() => {
        if (props.suggestion) setProtocolId(String(props.suggestion.id));
    }, [props.suggestion]);

    useEffect(() => {
        if (a.name === 'escalate' && escalationDraft) {
            setReason(escalationDraft.reason);
            setQuestion(escalationDraft.question);
            setAgentRunId(escalationDraft.agentRunId);
        }
    }, [escalationDraft, a.name]);

    const blocked = a.blockedReason;
    const id = `act-${a.name}`;
    const eligible = protocols.filter((p) => p.status === 'APPROVED' && (role !== 'technologist' || p.standingEligible));

    if (a.name === 'select_protocol') {
        return (
            <div className="space-y-2">
                <FieldLabel htmlFor={id}>{a.label}</FieldLabel>
                <NativeSelect id={id} value={protocolId} onChange={(e) => setProtocolId(e.target.value)}>
                    <option value="">{t('Choose from the institution library…')}</option>
                    {eligible.map((p) => (
                        <option key={p.id} value={p.id}>
                            {p.code} — {p.name}
                        </option>
                    ))}
                </NativeSelect>
                {a.reasonRequired && (
                    <>
                        <FieldLabel htmlFor={`${id}-r`} hint={t('required')}>
                            {t('Rationale')}
                        </FieldLabel>
                        <Textarea id={`${id}-r`} rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
                        <EvidencePicker evidence={evidence} value={evidenceIds} onChange={setEvidenceIds} />
                    </>
                )}
                <Button
                    size="sm"
                    disabled={busy || !protocolId || (a.reasonRequired && !reason.trim())}
                    onClick={() => post(caseId, a.name, { version, protocol_id: Number(protocolId), reason, evidence_ids: evidenceIds }, setBusy)}
                >
                    {a.label}
                </Button>
            </div>
        );
    }

    if (a.name === 'escalate') {
        return (
            <div className="space-y-2 rounded-lg border border-red-200 bg-red-50/50 p-3 dark:border-red-900 dark:bg-red-950/30">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-sm font-semibold">{a.label}</p>
                    {onRequestDraft && (
                        <Button size="sm" variant="outline" onClick={onRequestDraft} disabled={drafting}>
                            {drafting ? <Loader2 className="size-3.5 animate-spin" aria-hidden /> : <MarieAvatar size={16} />} {t('Draft with Marie')}
                        </Button>
                    )}
                </div>
                {agentRunId && (
                    <p className="text-xs text-teal-800 dark:text-teal-300">
                        {t('Drafted by Marie — review and edit before sending. A human sends it.')}
                    </p>
                )}
                <FieldLabel htmlFor={`${id}-r`} hint={t('required')}>
                    {t('Reason')}
                </FieldLabel>
                <Textarea id={`${id}-r`} rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
                <FieldLabel htmlFor={`${id}-q`}>{t('Question for the radiologist')}</FieldLabel>
                <Textarea id={`${id}-q`} rows={4} value={question} onChange={(e) => setQuestion(e.target.value)} />
                <Button
                    size="sm"
                    variant="destructive"
                    disabled={busy || !reason.trim()}
                    onClick={() => post(caseId, a.name, { version, reason, question, agent_run_id: agentRunId }, setBusy)}
                >
                    {t('Send escalation')}
                </Button>
            </div>
        );
    }

    if (a.name === 'record_decision') {
        const needsProtocol = decision === 'modify_protocol' || (decision === 'approve' && !currentProtocolId);
        const resolves = decision === 'approve' || decision === 'modify_protocol';
        const allReviewed = reviewable.every((f) => reviewed.includes(f.key));
        return (
            <div className="space-y-2 rounded-lg border p-3">
                <p className="text-sm font-semibold">{a.label}</p>
                <div role="radiogroup" aria-label={t('Decision')} className="grid grid-cols-2 gap-2">
                    {[
                        ['approve', t('Approve')],
                        ['modify_protocol', t('Modify protocol')],
                        ['request_information', t('Request information')],
                        ['decline', t('Decline')],
                    ].map(([v, l]) => (
                        <button
                            key={v}
                            type="button"
                            role="radio"
                            aria-checked={decision === v}
                            onClick={() => setDecision(v)}
                            className={`rounded-md border px-2 py-1.5 text-sm ${decision === v ? 'border-brand-navy bg-brand-navy text-white dark:bg-teal-400 dark:text-neutral-950' : 'bg-card'}`}
                        >
                            {l}
                        </button>
                    ))}
                </div>
                {(needsProtocol || decision === 'approve') && (
                    <>
                        <FieldLabel htmlFor={`${id}-p`}>{decision === 'modify_protocol' ? t('New protocol') : t('Protocol approved')}</FieldLabel>
                        <NativeSelect id={`${id}-p`} value={protocolId} onChange={(e) => setProtocolId(e.target.value)}>
                            <option value="">{t('Choose…')}</option>
                            {protocols
                                .filter((p) => p.status === 'APPROVED')
                                .map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.code} — {p.name}
                                    </option>
                                ))}
                        </NativeSelect>
                    </>
                )}
                <FieldLabel htmlFor={`${id}-r`} hint={t('required; returned to the team')}>
                    {t('Rationale')}
                </FieldLabel>
                <Textarea
                    id={`${id}-r`}
                    rows={3}
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                    placeholder={t('Your clinical reasoning (simulated decision).')}
                />
                {resolves && reviewable.length > 0 && (
                    <fieldset className="rounded-md border p-2">
                        <legend className="px-1 text-xs font-semibold">{t('Review each blocking finding (required, none pre-selected)')}</legend>
                        <ul className="space-y-1.5">
                            {reviewable.map((f) => (
                                <li key={f.key} className="flex items-start gap-2 text-sm">
                                    <input
                                        id={`${id}-f-${f.key}`}
                                        type="checkbox"
                                        className="mt-0.5 size-5 shrink-0"
                                        checked={reviewed.includes(f.key)}
                                        onChange={(e) => setReviewed(e.target.checked ? [...reviewed, f.key] : reviewed.filter((k) => k !== f.key))}
                                    />
                                    <label htmlFor={`${id}-f-${f.key}`}>
                                        <span title={f.ruleId}>{f.message}</span>
                                    </label>
                                </li>
                            ))}
                        </ul>
                    </fieldset>
                )}
                <EvidencePicker evidence={evidence} value={evidenceIds} onChange={setEvidenceIds} />
                <p className="text-muted-foreground text-xs">{t('Simulated decision for a research prototype. The AI does not decide or sign.')}</p>
                <Button
                    size="sm"
                    disabled={busy || !decision || !reason.trim() || (needsProtocol && !protocolId) || (resolves && !allReviewed)}
                    onClick={() =>
                        post(
                            caseId,
                            a.name,
                            {
                                version,
                                decision,
                                reason,
                                protocol_id: protocolId ? Number(protocolId) : null,
                                evidence_ids: evidenceIds,
                                reviewed_findings: resolves ? reviewed : [],
                            },
                            setBusy,
                        )
                    }
                >
                    {t('Record decision')}
                </Button>
            </div>
        );
    }

    if (a.name === 'record_acquisition') {
        return (
            <div className="space-y-2">
                <FieldLabel htmlFor={id} hint={t('optional')}>
                    {t('Acquisition note (simulated)')}
                </FieldLabel>
                <Textarea id={id} rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
                <Button size="sm" disabled={busy || !!blocked} onClick={() => post(caseId, a.name, { version, note }, setBusy)}>
                    {a.label}
                </Button>
            </div>
        );
    }

    if (a.reasonRequired) {
        const urgent = a.name === 'resolve_urgent_alert';
        return (
            <div className={`space-y-2 ${urgent ? 'rounded-lg border-2 border-red-600 bg-red-50/60 p-3 dark:bg-red-950/40' : ''}`}>
                <FieldLabel htmlFor={`${id}-r`} hint={t('required; recorded in the audit trail')}>
                    {urgent ? t('Your assessment (what you checked and what was done)') : t('Reason')}
                </FieldLabel>
                <Textarea id={`${id}-r`} rows={2} value={reason} onChange={(e) => setReason(e.target.value)} />
                <Button
                    size="sm"
                    variant={urgent ? 'destructive' : 'default'}
                    disabled={busy || !!blocked || !reason.trim()}
                    onClick={() => post(caseId, a.name, { version, reason }, setBusy)}
                >
                    {a.label}
                </Button>
            </div>
        );
    }

    return (
        <div>
            <Button size="sm" disabled={busy || !!blocked} onClick={() => post(caseId, a.name, { version }, setBusy)}>
                {busyState && <Loader2 className="size-3.5 animate-spin" />}
                {a.label}
            </Button>
        </div>
    );
}

function ActionItem({ a, props }: { a: WorkflowAction; props: Props }) {
    return (
        <div>
            <ActionForm a={a} props={props} />
            {a.blockedReason && (
                <p className="mt-1.5 flex items-start gap-1.5 text-xs text-red-800 dark:text-red-300">
                    <Ban className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                    <span>
                        <span className="font-semibold">{t('Blocked:')}</span> {a.blockedReason}
                    </span>
                </p>
            )}
        </div>
    );
}

export function ActionsPanel(props: Props) {
    const { actions, locked, role } = props;
    // Radiologist: the applicable decision comes first (in an exception, "Record decision"); actions the workflow
    // guard blocks right now are collapsed below it, with their blocked reasons kept visible inside the disclosure.
    // One render tree either way, so a decision being typed is never remounted when polling changes the blocked list.
    const ready = actions.filter((a) => !a.blockedReason);
    const blocked = actions.filter((a) => a.blockedReason);
    const collapse = role === 'radiologist' && ready.length > 0 && blocked.length > 0;
    const first = collapse ? [...ready].sort((x, y) => Number(y.name === 'record_decision') - Number(x.name === 'record_decision')) : actions;
    return (
        <Panel title={t('Your next step')} id="actions-h">
            {locked && actions.length > 0 && (
                <p className="mb-3 flex items-center gap-1.5 rounded-md bg-amber-50 px-2 py-1.5 text-xs font-medium text-amber-950 dark:bg-amber-950 dark:text-amber-50">
                    <Lock className="size-3.5" aria-hidden /> {t('Paused: review the changes shown above, then confirm to continue.')}
                </p>
            )}
            {actions.length === 0 ? (
                <p className="text-muted-foreground flex items-center gap-2 text-sm">
                    <Lock className="size-4" aria-hidden /> {t('No action for your role at this step. The case updates automatically.')}
                </p>
            ) : (
                <div className="space-y-4">
                    {first.map((a) => (
                        <ActionItem key={a.name} a={a} props={props} />
                    ))}
                </div>
            )}
            {collapse && (
                <details className="mt-4 border-t pt-3">
                    <summary className="text-muted-foreground cursor-pointer text-xs font-medium">
                        {t('Other actions (unavailable now) (:n)', { n: blocked.length })}
                    </summary>
                    <div className="mt-3 space-y-4">
                        {blocked.map((a) => (
                            <ActionItem key={a.name} a={a} props={props} />
                        ))}
                    </div>
                </details>
            )}
        </Panel>
    );
}
