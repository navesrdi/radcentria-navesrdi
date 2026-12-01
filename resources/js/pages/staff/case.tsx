import { ActionsPanel } from '@/components/rc/case/actions-panel';
import { AfterSignPanel, type AfterSignData } from '@/components/rc/case/aftersign-panel';
import { AgentPanel } from '@/components/rc/case/agent-panel';
import { ChangesSinceIntake, EscalationsAndDecisions } from '@/components/rc/case/decisions-panel';
import { FactsPanel } from '@/components/rc/case/facts-panel';
import { ScreeningPanel } from '@/components/rc/case/screening-panel';
import { EvidenceCardView } from '@/components/rc/evidence-card';
import { Panel } from '@/components/rc/fields';
import { StatusPill, formatDateTime } from '@/components/rc/status';
import { Timeline } from '@/components/rc/timeline';
import AppLayout from '@/layouts/app-layout';
import { type SharedData } from '@/types';
import {
    type CaseHeader,
    type ChatMessage,
    type Decision,
    type EscalationItem,
    type EvidenceCard,
    type Fact,
    type FactItem,
    type Protocol,
    type Screening,
    type TimelineEvent,
    type UrgentAlertItem,
    type WorkflowAction,
} from '@/types/case';
import { Head, usePage, usePoll } from '@inertiajs/react';
import { Ban, Info, QrCode, RefreshCw, ShieldCheck, Siren } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface Props {
    case: CaseHeader;
    policy: { presetLabel: string; protocol_assignment_actor: string };
    actions: WorkflowAction[];
    facts: FactItem[];
    drafts: Fact[];
    screening: Screening;
    evidence: EvidenceCard[];
    protocols: Protocol[];
    escalations: EscalationItem[];
    decisions: Decision[];
    changesSinceIntake: Fact[];
    timeline: TimelineEvent[];
    messages: ChatMessage[];
    passport: { issuedAt: string; redeemedAt: string | null; expired: boolean; revoked: boolean } | null;
    urgent: { active: boolean; alerts: UrgentAlertItem[] };
    aftersign: AfterSignData | null;
    blockers: string[];
    [key: string]: unknown;
}

export default function CasePage() {
    const { auth } = usePage<SharedData>().props;
    const p = usePage<Props>().props;
    const c = p.case;
    const role = auth.user.role;

    usePoll(8000);

    // Optimistic concurrency: the version this user is working from. Background polling never replaces it silently.
    // The user's own submissions are adopted automatically; anyone else's change must be reviewed before acting.
    // Keyed by case id: Inertia may reuse this component when navigating to another case.
    const [base, setBase] = useState({ id: c.id, version: c.version });
    const baseVersion = base.id === c.id ? base.version : c.version;
    const setBaseVersion = (version: number) => setBase({ id: c.id, version });
    const foreign = p.timeline.filter((e) => (e.version ?? 0) > baseVersion && e.actor !== auth.user.name);
    useEffect(() => {
        if (c.version !== baseVersion && foreign.length === 0) setBaseVersion(c.version);
    }, [c.version, baseVersion, foreign.length]); // eslint-disable-line react-hooks/exhaustive-deps
    const stale = c.version !== baseVersion && foreign.length > 0;
    const changedFacts = p.changesSinceIntake.filter((f) => f.caseVersion > baseVersion);

    const [draft, setDraft] = useState<{ reason: string; question: string; agentRunId: number | null } | null>(null);
    const [drafting, setDrafting] = useState(false);
    const draftRequest = useRef<(() => void) | null>(null);

    const canEditFacts = role === 'nurse';
    const isRadiologist = role === 'radiologist';
    const hasEscalate = p.actions.some((a) => a.name === 'escalate');

    const aftersignPanel = p.aftersign ? <AfterSignPanel caseId={c.id} data={p.aftersign} /> : null;
    const lastDecisionVersion = p.decisions.length ? p.decisions[p.decisions.length - 1].caseVersion : null;
    const actionsPanel = (
        <ActionsPanel
            caseId={c.id}
            version={baseVersion}
            locked={stale}
            actions={p.actions}
            protocols={p.protocols}
            currentProtocolId={c.protocol?.id ?? null}
            evidence={p.evidence}
            role={role}
            escalationDraft={draft}
            drafting={drafting}
            onRequestDraft={hasEscalate ? () => draftRequest.current?.() : undefined}
        />
    );
    const orderPanel = (
        <Panel title="Imaging order & protocol" id="protocol-h">
            <p className="text-sm">
                <span className="font-semibold">Order:</span> {c.examName} · {c.modality} · {c.bodyRegion ?? 'region not recorded'} ·{' '}
                {c.contrast === 'none' ? 'no contrast' : 'IV iodinated contrast'}
            </p>
            {c.protocol ? (
                <>
                    <p className="mt-2 text-sm font-semibold">
                        {c.protocol.code} — {c.protocol.name}
                    </p>
                    <p className="text-muted-foreground mt-1 text-sm">{c.protocol.indications}</p>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {c.protocol.bodyRegion} · Contrast: {c.protocol.contrast === 'none' ? 'none' : 'IV iodinated'} · {c.protocol.notes}
                    </p>
                    <p className="mt-1 text-xs font-medium text-amber-800 dark:text-amber-300">Demo protocol — synthetic</p>
                </>
            ) : (
                <p className="text-muted-foreground mt-1 text-sm">No protocol assigned yet.</p>
            )}
        </Panel>
    );
    const evidencePanel = (
        <Panel
            title="Supporting evidence"
            id="evidence-h"
            actions={<span className="text-muted-foreground text-xs">Suggested by the rules — not yet reviewed</span>}
        >
            <div className="space-y-2">
                {p.evidence.filter((e) => e.relevant).length === 0 && (
                    <p className="text-muted-foreground flex items-center gap-1.5 text-xs">
                        <Info className="size-3.5" aria-hidden /> No rule-linked sources for the current findings.
                    </p>
                )}
                {p.evidence
                    .filter((e) => e.relevant)
                    .map((e) => (
                        <EvidenceCardView key={e.id} card={e} />
                    ))}
            </div>
        </Panel>
    );
    const factsPanel = <FactsPanel facts={p.facts} caseId={c.id} version={baseVersion} canEdit={canEditFacts && !stale} egfr={p.screening.egfr} />;
    const agentPanel = (
        <AgentPanel
            caseId={c.id}
            role={role}
            messages={p.messages}
            evidence={p.evidence}
            canDraftEscalation={hasEscalate}
            onDraft={(d) => setDraft(d)}
            registerDraftTrigger={(fn) => (draftRequest.current = fn)}
            onDraftingChange={setDrafting}
        />
    );
    const timelinePanel = (
        <Panel
            title="Timeline (audit)"
            id="timeline-h"
            actions={<span className="text-muted-foreground text-xs">Field names only — no medical payload</span>}
        >
            <Timeline events={p.timeline} />
        </Panel>
    );

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Worklist', href: '/worklist' },
                { title: `${c.patient.name} · ${c.reference}`, href: `/cases/${c.id}` },
            ]}
        >
            <Head title={`${c.patient.name} — ${c.examName}`} />
            <div className="flex flex-1 flex-col gap-4 p-4 lg:p-6">
                {/* Case header */}
                <header className="rounded-xl border bg-white p-4 dark:bg-neutral-900">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div>
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="text-lg font-semibold">{c.examName}</h1>
                                <StatusPill tone={c.stateTone}>{c.stateLabel}</StatusPill>
                                {c.isSandbox && <span className="rounded bg-teal-100 px-1.5 py-0.5 text-xs font-medium text-teal-800">sandbox</span>}
                            </div>
                            <p className="text-muted-foreground mt-1 text-sm">
                                <strong className="text-foreground">{c.patient.name}</strong> · {c.patient.ageLabel} ·{' '}
                                {c.patient.sex === 'F' ? 'female' : c.patient.sex === 'M' ? 'male' : 'clinical sex not recorded'}
                                {c.patient.administrativeGender && ` (administrative gender: ${c.patient.administrativeGender})`} · MRN{' '}
                                {c.patient.mrn} {c.patient.synthetic && '(synthetic)'}
                                {c.patient.external === 'siim_fhir' && ' · imported from SIIM FHIR'}
                            </p>
                            {c.indication && <p className="text-muted-foreground mt-0.5 text-sm">{c.indication}</p>}
                        </div>
                        <dl className="grid grid-cols-2 gap-x-6 gap-y-1 text-xs sm:grid-cols-4 lg:text-right">
                            <div>
                                <dt className="text-muted-foreground">Case version</dt>
                                <dd className="font-semibold">v{c.version}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">Workflow</dt>
                                <dd className="font-semibold">{c.presetLabel}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">Protocol</dt>
                                <dd className="font-semibold">{c.protocol ? c.protocol.code : 'Not assigned'}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">Scheduled</dt>
                                <dd className="font-semibold">{formatDateTime(c.scheduledAt)}</dd>
                            </div>
                        </dl>
                    </div>
                    {p.passport && (
                        <p className="text-muted-foreground mt-2 flex items-center gap-1.5 text-xs">
                            <QrCode className="size-3.5" aria-hidden />
                            Imaging Passport issued {formatDateTime(p.passport.issuedAt)}
                            {p.passport.redeemedAt
                                ? ` · redeemed ${formatDateTime(p.passport.redeemedAt)}`
                                : p.passport.revoked
                                  ? ' · revoked'
                                  : p.passport.expired
                                    ? ' · expired'
                                    : ' · not yet redeemed'}
                        </p>
                    )}
                </header>

                {p.urgent.active && (
                    <div
                        role="alert"
                        className="flex items-start gap-3 rounded-lg border-2 border-red-600 bg-red-50 p-3 text-red-950 dark:bg-red-950 dark:text-red-50"
                    >
                        <Siren className="mt-0.5 size-5 shrink-0" aria-hidden />
                        <div className="text-sm">
                            <p className="font-bold">Active urgent alert — routine progression is blocked</p>
                            {p.urgent.alerts
                                .filter((a) => a.status === 'OPEN')
                                .map((a) => (
                                    <p key={a.id}>
                                        {a.sourceLabel}
                                        {a.raisedBy ? ` · ${a.raisedBy}` : ''} · {formatDateTime(a.raisedAt)}
                                    </p>
                                ))}
                            <p className="mt-1">
                                {role === 'nurse' || role === 'radiologist'
                                    ? 'Assess the patient now, then document the assessment with “Resolve urgent alert” below.'
                                    : 'Notify a nurse or radiologist now. Only they can resolve the alert after assessing the patient.'}
                            </p>
                        </div>
                    </div>
                )}

                {stale && (
                    <div
                        role="alert"
                        className="rounded-lg border-2 border-amber-500 bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-50"
                    >
                        <p className="flex items-center gap-2 font-semibold">
                            <RefreshCw className="size-4" aria-hidden /> This case changed while you were working (v{baseVersion} → v{c.version}).
                            Review before acting.
                        </p>
                        <ul className="mt-1 ml-6 list-disc">
                            {foreign.map((e) => (
                                <li key={e.id}>
                                    {e.label} · {e.actor}
                                    {e.fields.length > 0 && ` · ${e.fields.join(', ')}`}
                                    {e.from || e.to ? ` · ${e.from ?? ''} → ${e.to ?? ''}` : ''}
                                </li>
                            ))}
                            {changedFacts.map((f) => (
                                <li key={`f${f.id}`}>
                                    {f.label}: {f.previousValue ?? '—'} → <strong>{f.value}</strong>
                                    {f.changes && f.changes.length > 0 && ` (${f.changes.join(', ')} changed)`}
                                </li>
                            ))}
                        </ul>
                        <p className="mt-1 text-xs">
                            Your actions are paused so a decision is never submitted against information you have not seen.
                        </p>
                        <button
                            type="button"
                            className="mt-2 rounded-md border border-amber-600 bg-white px-3 py-1 text-xs font-semibold text-amber-950 dark:bg-neutral-900 dark:text-amber-50"
                            onClick={() => setBaseVersion(c.version)}
                        >
                            I have reviewed these changes
                        </button>
                    </div>
                )}

                {p.blockers.length > 0 && ['technologist', 'radiologist'].includes(role) && (
                    <div className="rounded-lg border bg-white p-3 text-sm dark:bg-neutral-900" aria-label="Safety gates">
                        <p className="flex items-center gap-1.5 font-semibold">
                            <ShieldCheck className="size-4 text-teal-700" aria-hidden /> Safety gates on the path to acquisition{' '}
                            <span className="text-muted-foreground text-xs font-normal">(rules engine and workflow guard — not AI)</span>
                        </p>
                        <ul className="mt-1 space-y-0.5">
                            {p.blockers.map((b, i) => (
                                <li key={i} className="flex items-start gap-1.5 text-xs text-red-800 dark:text-red-300">
                                    <Ban className="mt-0.5 size-3.5 shrink-0" aria-hidden /> {b}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {isRadiologist ? (
                    /* Radiologist: clinical priority order. Urgent alerts and safety gates are shown above. */
                    <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_420px]">
                        <div className="flex min-w-0 flex-col gap-4">
                            {/* 2. Relevant changes since the previous review */}
                            <ChangesSinceIntake changes={p.changesSinceIntake} sinceVersion={lastDecisionVersion} />
                            {/* 3. Screening and conflicting / unknown information */}
                            <ScreeningPanel screening={p.screening} evidence={p.evidence} />
                            {/* 4. Imaging order and proposed protocol */}
                            {orderPanel}
                            {/* 5. Escalation summary (and earlier decisions) */}
                            <EscalationsAndDecisions escalations={p.escalations} decisions={p.decisions} evidence={p.evidence} />
                            {/* 6. Supporting evidence (suggested by the rules, not yet reviewed) */}
                            {evidencePanel}
                            {/* 7. Clinical decision (nothing preselected) */}
                            {actionsPanel}
                            {/* After acquisition: report and closed-loop follow-up (AfterSign) */}
                            {aftersignPanel}
                            {agentPanel}
                            {timelinePanel}
                        </div>
                        <aside className="flex min-w-0 flex-col gap-4" aria-label="Case facts">
                            {factsPanel}
                        </aside>
                    </div>
                ) : (
                    <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_420px]">
                        <div className="flex min-w-0 flex-col gap-4">
                            {actionsPanel}
                            {aftersignPanel}
                            {orderPanel}
                            {p.escalations.length > 0 && <ChangesSinceIntake changes={p.changesSinceIntake} sinceVersion={lastDecisionVersion} />}
                            <EscalationsAndDecisions escalations={p.escalations} decisions={p.decisions} evidence={p.evidence} />
                            {agentPanel}
                            {timelinePanel}
                        </div>
                        <aside className="flex min-w-0 flex-col gap-4" aria-label="Case context">
                            <ScreeningPanel screening={p.screening} evidence={p.evidence} />
                            {factsPanel}
                            {evidencePanel}
                        </aside>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
