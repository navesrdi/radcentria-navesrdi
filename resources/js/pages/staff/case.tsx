import { ActionsPanel } from '@/components/rc/case/actions-panel';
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
    type WorkflowAction,
} from '@/types/case';
import { Head, router, usePage, usePoll } from '@inertiajs/react';
import { Info, QrCode, RefreshCw } from 'lucide-react';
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
    [key: string]: unknown;
}

export default function CasePage() {
    const { auth } = usePage<SharedData>().props;
    const p = usePage<Props>().props;
    const c = p.case;
    const role = auth.user.role;

    usePoll(8000);

    // Tell the user when the case changed under them (optimistic versioning made visible).
    // Changes made by this user's own submissions don't trigger the notice.
    const lastVersion = useRef(c.version);
    const ownEdit = useRef(false);
    const [changedTo, setChangedTo] = useState<number | null>(null);
    useEffect(() => router.on('start', (e) => void (e.detail.visit.method !== 'get' && (ownEdit.current = true))), []);
    useEffect(() => {
        if (c.version !== lastVersion.current) {
            if (!ownEdit.current) setChangedTo(c.version);
            ownEdit.current = false;
            lastVersion.current = c.version;
        }
    }, [c.version]);

    const [draft, setDraft] = useState<{ reason: string; question: string; agentRunId: number | null } | null>(null);
    const [drafting, setDrafting] = useState(false);
    const draftRequest = useRef<(() => void) | null>(null);

    const canEditFacts = role === 'nurse';
    const isRadiologist = role === 'radiologist';
    const hasEscalate = p.actions.some((a) => a.name === 'escalate');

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
                                <strong className="text-foreground">{c.patient.name}</strong> · {c.patient.age} y · {c.patient.sex === 'F' ? 'female' : c.patient.sex === 'M' ? 'male' : 'sex not recorded'} · MRN{' '}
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
                            {p.passport.redeemedAt ? ` · redeemed ${formatDateTime(p.passport.redeemedAt)}` : p.passport.revoked ? ' · revoked' : p.passport.expired ? ' · expired' : ' · not yet redeemed'}
                        </p>
                    )}
                </header>

                {changedTo && (
                    <div role="status" className="flex items-center gap-2 rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100">
                        <RefreshCw className="size-4" aria-hidden />
                        This case was updated to v{changedTo} while you were viewing it. Review the changes before acting.
                        <button type="button" className="ml-auto text-xs underline" onClick={() => setChangedTo(null)}>
                            Dismiss
                        </button>
                    </div>
                )}

                <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_420px]">
                    <div className="flex min-w-0 flex-col gap-4">
                        <ActionsPanel
                            caseId={c.id}
                            version={c.version}
                            actions={p.actions}
                            protocols={p.protocols}
                            currentProtocolId={c.protocol?.id ?? null}
                            evidence={p.evidence}
                            role={role}
                            escalationDraft={draft}
                            drafting={drafting}
                            onRequestDraft={hasEscalate ? () => draftRequest.current?.() : undefined}
                        />

                        {c.protocol && (
                            <Panel title="Protocol card" id="protocol-h">
                                <p className="text-sm font-semibold">
                                    {c.protocol.code} — {c.protocol.name}
                                </p>
                                <p className="text-muted-foreground mt-1 text-sm">{c.protocol.indications}</p>
                                <p className="text-muted-foreground mt-1 text-xs">
                                    Contrast: {c.protocol.contrast === 'none' ? 'none' : 'IV iodinated'} · {c.protocol.notes}
                                </p>
                                <p className="mt-1 text-xs font-medium text-amber-800">Demo protocol — synthetic</p>
                            </Panel>
                        )}

                        {(isRadiologist || p.escalations.length > 0) && <ChangesSinceIntake changes={p.changesSinceIntake} />}

                        <EscalationsAndDecisions escalations={p.escalations} decisions={p.decisions} evidence={p.evidence} />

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

                        <Panel title="Timeline (audit)" id="timeline-h" actions={<span className="text-muted-foreground text-xs">Field names only — no medical payload</span>}>
                            <Timeline events={p.timeline} />
                        </Panel>
                    </div>

                    <aside className="flex min-w-0 flex-col gap-4" aria-label="Case context">
                        <ScreeningPanel screening={p.screening} evidence={p.evidence} />
                        <FactsPanel facts={p.facts} caseId={c.id} version={c.version} canEdit={canEditFacts} egfr={p.screening.egfr} />
                        <Panel title="Evidence cards" id="evidence-h">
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
                    </aside>
                </div>
            </div>
        </AppLayout>
    );
}
