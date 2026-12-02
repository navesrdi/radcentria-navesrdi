import { ActionsPanel } from '@/components/rc/case/actions-panel';
import { AfterSignPanel, type AfterSignData } from '@/components/rc/case/aftersign-panel';
import { AgentPanel } from '@/components/rc/case/agent-panel';
import { ChangesSinceIntake, EscalationsAndDecisions } from '@/components/rc/case/decisions-panel';
import { FactsPanel, NurseChecklist } from '@/components/rc/case/facts-panel';
import { ProtocolRecommendation } from '@/components/rc/case/protocol-recommendation';
import { ReadinessPanel, type ReadinessRow } from '@/components/rc/case/readiness-panel';
import { ScreeningPanel } from '@/components/rc/case/screening-panel';
import { UrgentPanel, type UrgentData } from '@/components/rc/case/urgent-panel';
import { EvidenceCardView } from '@/components/rc/evidence-card';
import { Panel } from '@/components/rc/fields';
import { CareTimeline, type CareTimelineData } from '@/components/rc/journey';
import { MarieAvatar } from '@/components/rc/marie';
import { PatientQuestionsPanel, type MyQuestion } from '@/components/rc/patient-extras';
import { StatusPill, formatDateTime } from '@/components/rc/status';
import { Timeline } from '@/components/rc/timeline';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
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
import { Head, Link, usePage, usePoll } from '@inertiajs/react';
import { ArrowRight, Ban, Info, QrCode, RefreshCw } from 'lucide-react';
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
    urgent: UrgentData;
    patientQuestions: MyQuestion[];
    orders: {
        id: number;
        reference: string;
        status: string;
        version: number;
        source: string;
        rawText: string;
        reviewRequired: boolean;
        reviewReason: string | null;
        proposalStatus: string | null;
        baseProtocol: string | null;
    }[];
    aftersign: AfterSignData | null;
    blockers: string[];
    reviewable: { key: string; ruleId: string; message: string }[];
    readiness: ReadinessRow[];
    care: CareTimelineData;
    [key: string]: unknown;
}

export default function CasePage() {
    const { auth } = usePage<SharedData>().props;
    const t = useT();
    const p = usePage<Props>().props;
    const c = p.case;
    const role = auth.user.role;

    // Background refresh keeps case, actions, blockers, urgent alerts, facts and timeline fresh; it skips the heavy,
    // rarely-changing props (evidence catalog, protocol library, rule set, chat history: Marie reloads it herself).
    usePoll(8000, { except: ['evidence', 'protocols', 'messages', 'ruleset'] });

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
    const hasEscalate = p.actions.some((a) => a.name === 'escalate');

    const aftersignPanel = p.aftersign ? <AfterSignPanel caseId={c.id} data={p.aftersign} /> : null;
    const [suggestion, setSuggestion] = useState<{ id: number; nonce: number } | null>(null);
    const lastDecisionVersion = p.decisions.length ? p.decisions[p.decisions.length - 1].caseVersion : null;
    const actionsPanel = (
        <ActionsPanel
            caseId={c.id}
            version={baseVersion}
            locked={stale}
            actions={p.actions.filter((a) => a.name !== 'resolve_urgent_alert')}
            protocols={p.protocols}
            currentProtocolId={c.protocol?.id ?? null}
            evidence={p.evidence}
            reviewable={p.reviewable}
            role={role}
            escalationDraft={draft}
            drafting={drafting}
            onRequestDraft={hasEscalate ? () => draftRequest.current?.() : undefined}
            suggestion={suggestion}
        />
    );
    // Marie's protocol recommendation: radiologist always (before a decision), technologist when choosing a protocol.
    const protocolStep = p.actions.some((a) => a.name === 'select_protocol' || a.name === 'record_decision');
    const showRecommendation =
        (role === 'radiologist' || (role === 'technologist' && protocolStep)) && !['ACQUISITION_COMPLETE', 'COMPLETE'].includes(c.state);
    const recommendation = showRecommendation ? (
        <ProtocolRecommendation
            caseId={c.id}
            caseVersion={c.version}
            canUse={protocolStep && !stale}
            technologist={role === 'technologist'}
            onUse={(id) => {
                setSuggestion({ id, nonce: Date.now() });
                document.getElementById('actions-h')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }}
        />
    ) : null;
    const contrastLabel = (x: string | undefined | null) =>
        x === 'none' ? t('no contrast') : x === 'iv_gadolinium' ? t('IV gadolinium-based contrast') : t('IV iodinated contrast');
    const proposal = p.orders.find((o) => o.baseProtocol);
    const orderPanel = (
        <Panel title={t('Protocol')} id="protocol-h">
            <dl className="divide-y text-sm">
                <div className="grid gap-1 py-2 sm:grid-cols-[8rem_1fr]">
                    <dt className="text-muted-foreground">{t('Requested')}</dt>
                    <dd>
                        <span className="font-medium">{c.examName}</span> · {c.bodyRegion ?? t('region not recorded')} · {contrastLabel(c.contrast)}
                        {p.orders.map((o) => (
                            <span key={o.id} className="text-muted-foreground block text-xs">
                                {t('Requisition')}{' '}
                                <Link className="underline" href={route('orders.show', o.id)}>
                                    {o.reference}
                                </Link>{' '}
                                · {t(o.status.replace(/_/g, ' '))}
                                {o.reviewRequired && (
                                    <span className="ml-1 font-medium text-amber-800 dark:text-amber-200">
                                        · {t('changed after linking (:what): radiologist review required', { what: o.reviewReason ?? '' })}
                                    </span>
                                )}
                            </span>
                        ))}
                    </dd>
                </div>
                <div className="grid gap-1 py-2 sm:grid-cols-[8rem_1fr]">
                    <dt className="text-muted-foreground">{t('Suggested')}</dt>
                    <dd>
                        {proposal ? (
                            <span>
                                {proposal.baseProtocol} <span className="text-muted-foreground text-xs">({t('proposal, not an authorization')})</span>
                            </span>
                        ) : (
                            <span className="text-muted-foreground">{t('No proposal')}</span>
                        )}
                    </dd>
                </div>
                <div className="grid gap-1 py-2 sm:grid-cols-[8rem_1fr]">
                    <dt className="text-muted-foreground">{t('Assigned')}</dt>
                    <dd>
                        {c.protocol ? (
                            <>
                                <span className="font-semibold">
                                    {c.protocol.code} — {c.protocol.name}
                                </span>
                                <span className="text-muted-foreground block text-xs">
                                    {c.protocol.bodyRegion} · {contrastLabel(c.protocol.contrast)}
                                    {c.protocol.notes ? ` · ${t(c.protocol.notes)}` : ''} · {t('Demo protocol — synthetic')}
                                </span>
                            </>
                        ) : (
                            <span className="text-muted-foreground">{t('No protocol assigned yet.')}</span>
                        )}
                    </dd>
                </div>
            </dl>
        </Panel>
    );
    const evidencePanel = (
        <Panel
            title={t('Supporting evidence')}
            id="evidence-h"
            actions={<span className="text-muted-foreground text-xs">{t('Suggested by the rules, not yet reviewed by you')}</span>}
        >
            <div className="space-y-2">
                {p.evidence.filter((e) => e.relevant).length === 0 && (
                    <p className="text-muted-foreground flex items-center gap-1.5 text-xs">
                        <Info className="size-3.5" aria-hidden /> {t('No rule-linked sources for the current findings.')}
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
            title={t('Timeline (audit)')}
            id="timeline-h"
            actions={<span className="text-muted-foreground text-xs">{t('Field names only — no medical payload')}</span>}
        >
            <Timeline events={p.timeline} />
        </Panel>
    );

    const postAcquisition = ['ACQUISITION_COMPLETE', 'COMPLETE'].includes(c.state);
    const [tab, setTab] = useState<'context' | 'history' | 'evidence' | 'marie'>('context');
    const openMarie = () => {
        setTab('marie');
        requestAnimationFrame(() => document.getElementById('workspace-tabs')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    };
    const openQuestions = p.patientQuestions.filter((q) => q.status === 'open').length > 0;
    const blockersPlain = p.blockers.map((b) => b.replace(/\s*\[[a-z0-9_.-]+\]\s*$/i, ''));
    // Patient answers still waiting for nursing verification (same rule as the nurse checklist's "Confirm with the patient").
    const pendingVerification = p.facts.filter(
        (f) => f.key !== 'urgent_symptoms' && f.key !== 'staff_note' && f.current?.source === 'patient_reported' && f.safety,
    ).length;

    // The main work area: one task per role. Everything else is one tab away.
    let main: React.ReactNode;
    if (postAcquisition && aftersignPanel) {
        main = (
            <>
                {aftersignPanel}
                {actionsPanel}
            </>
        );
    } else if (role === 'nurse') {
        main = (
            <>
                <NurseChecklist facts={p.facts} caseId={c.id} version={baseVersion} canEdit={canEditFacts && !stale} />
                {actionsPanel}
                {openQuestions && <PatientQuestionsPanel caseId={c.id} questions={p.patientQuestions} role={role} />}
            </>
        );
    } else if (role === 'radiologist') {
        main = (
            // Marie's recommendation and the decision come first in reading order (right after the header on phones, and
            // for keyboard and screen-reader users); on wide screens they stay in the sticky right column.
            <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <div className="flex min-w-0 flex-col gap-4 xl:sticky xl:top-4 xl:order-2 xl:self-start">
                    {recommendation}
                    {actionsPanel}
                    {orderPanel}
                </div>
                <div className="flex min-w-0 flex-col gap-4 xl:order-1">
                    <ChangesSinceIntake changes={p.changesSinceIntake} sinceVersion={lastDecisionVersion} />
                    <ScreeningPanel screening={p.screening} evidence={p.evidence} />
                    {p.escalations.length > 0 && (
                        <EscalationsAndDecisions escalations={p.escalations} decisions={p.decisions} evidence={p.evidence} />
                    )}
                </div>
            </div>
        );
    } else {
        main = (
            <>
                {recommendation}
                {orderPanel}
                {actionsPanel}
                {p.case.modality === 'MR' && <MriLink caseId={p.case.id} />}
            </>
        );
    }

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Worklist'), href: '/worklist' },
                { title: `${c.patient.name} · ${c.reference}`, href: `/cases/${c.id}` },
            ]}
        >
            <Head title={`${c.patient.name} — ${c.examName}`} />
            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-4 p-4 lg:p-6">
                {/* Compact header: patient, exam, state, role. Details on demand. */}
                <header className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0">
                        <p className="text-muted-foreground text-sm">
                            <strong className="text-foreground">{c.patient.name}</strong> · {c.patient.ageLabel} ·{' '}
                            {c.patient.sex === 'F' ? t('female') : c.patient.sex === 'M' ? t('male') : t('clinical sex not recorded')}
                        </p>
                        <h1 className="mt-0.5 flex flex-wrap items-center gap-2 text-xl font-semibold tracking-tight">
                            {c.examName} <StatusPill tone={c.stateTone}>{c.stateLabel}</StatusPill>
                        </h1>
                        {c.indication && <p className="text-muted-foreground mt-0.5 text-sm">{c.indication}</p>}
                    </div>
                    <div className="flex shrink-0 items-center gap-2">
                        <span className="text-muted-foreground text-xs">
                            {auth.user.roleLabel} · {c.presetLabel}
                        </span>
                        <button
                            type="button"
                            onClick={openMarie}
                            className="hover:bg-accent inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium"
                        >
                            <MarieAvatar size={18} /> {t('Ask Marie')}
                        </button>
                    </div>
                </header>

                {stale && (
                    <div
                        role="alert"
                        className="rounded-lg border-2 border-amber-500 bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-50"
                    >
                        <p className="flex items-center gap-2 font-semibold">
                            <RefreshCw className="size-4" aria-hidden />{' '}
                            {t('This case changed while you were working (v:from → v:to). Review before acting.', {
                                from: baseVersion,
                                to: c.version,
                            })}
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
                                    {f.changes &&
                                        f.changes.length > 0 &&
                                        ` (${t('changed: :what', { what: f.changes.map((x) => t(x)).join(', ') })})`}
                                </li>
                            ))}
                        </ul>
                        <p className="mt-1 text-xs">
                            {t('Your actions are paused so a decision is never submitted against information you have not seen.')}
                        </p>
                        <button
                            type="button"
                            className="bg-card mt-2 rounded-md border border-amber-600 px-3 py-1 text-xs font-semibold text-amber-950 dark:text-amber-50"
                            onClick={() => setBaseVersion(c.version)}
                        >
                            {t('I have reviewed these changes')}
                        </button>
                    </div>
                )}

                {p.urgent.active && <UrgentPanel caseId={c.id} version={baseVersion} locked={stale} data={p.urgent} />}

                <NextStep
                    actions={p.actions.filter((a) => a.name !== 'resolve_urgent_alert')}
                    urgentOpen={p.urgent.active && role !== 'admin'}
                    blockers={blockersPlain}
                    care={p.care}
                    role={role}
                    roleLabel={auth.user.roleLabel}
                    pendingVerification={role === 'nurse' && !postAcquisition ? pendingVerification : 0}
                    gatesOpen={role === 'radiologist' && blockersPlain.length > 0}
                />

                <div className="flex min-w-0 flex-col gap-4">{main}</div>

                {/* Secondary information, on demand. Panels stay mounted (Marie's draft, polling) and are only hidden. */}
                <section id="workspace-tabs" aria-label={t('Case details')} className="scroll-mt-4">
                    <div role="tablist" aria-label={t('Case details')} className="flex flex-wrap gap-1 border-b">
                        {(
                            [
                                ['context', t('Clinical context')],
                                ['history', t('History')],
                                ['evidence', t('Evidence')],
                                ['marie', t('Marie')],
                            ] as const
                        ).map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                id={`tab-${key}`}
                                aria-selected={tab === key}
                                aria-controls={`tabpanel-${key}`}
                                onClick={() => setTab(key)}
                                className={`-mb-px border-b-2 px-3 py-2 text-sm font-medium ${tab === key ? 'border-brand-teal text-foreground' : 'text-muted-foreground hover:text-foreground border-transparent'}`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                    <div role="tabpanel" id="tabpanel-context" aria-labelledby="tab-context" hidden={tab !== 'context'} className="mt-4">
                        <div className="grid gap-4 lg:grid-cols-2">
                            <div className="flex min-w-0 flex-col gap-4">
                                {role !== 'radiologist' && <ScreeningPanel screening={p.screening} evidence={p.evidence} />}
                                {p.readiness && <ReadinessPanel rows={p.readiness} />}
                                {role !== 'technologist' && !postAcquisition && orderPanel}
                                {p.case.modality === 'MR' && role !== 'technologist' && <MriLink caseId={p.case.id} />}
                            </div>
                            <div className="flex min-w-0 flex-col gap-4">
                                {role !== 'nurse' && factsPanel}
                                {!openQuestions && <PatientQuestionsPanel caseId={c.id} questions={p.patientQuestions} role={role} />}
                                {!p.urgent.active && p.urgent.alerts.length > 0 && (
                                    <UrgentPanel caseId={c.id} version={baseVersion} locked={stale} data={p.urgent} />
                                )}
                            </div>
                        </div>
                    </div>
                    <div
                        role="tabpanel"
                        id="tabpanel-history"
                        aria-labelledby="tab-history"
                        hidden={tab !== 'history'}
                        className="mt-4 flex flex-col gap-4"
                    >
                        <CareTimeline data={p.care} />
                        {(role !== 'radiologist' || p.escalations.length === 0) && (
                            <EscalationsAndDecisions escalations={p.escalations} decisions={p.decisions} evidence={p.evidence} />
                        )}
                        {role !== 'radiologist' && <ChangesSinceIntake changes={p.changesSinceIntake} sinceVersion={lastDecisionVersion} />}
                        <CaseDetails c={c} passport={p.passport} />
                        {timelinePanel}
                    </div>
                    <div role="tabpanel" id="tabpanel-evidence" aria-labelledby="tab-evidence" hidden={tab !== 'evidence'} className="mt-4">
                        {evidencePanel}
                    </div>
                    <div role="tabpanel" id="tabpanel-marie" aria-labelledby="tab-marie" hidden={tab !== 'marie'} className="mt-4">
                        {agentPanel}
                    </div>
                </section>
            </div>
        </AppLayout>
    );
}

function MriLink({ caseId }: { caseId: number }) {
    const t = useT();
    return (
        <section aria-labelledby="mri-link-h" className="bg-card flex flex-wrap items-center justify-between gap-2 rounded-xl border p-4">
            <div className="min-w-0">
                <h2 id="mri-link-h" className="text-sm font-semibold">
                    {t('MRI safety')}
                </h2>
                <p className="text-muted-foreground text-sm">{t('Implants and devices are documented and verified in the MRI Safety Navigator.')}</p>
            </div>
            <Link
                href={route('mri.show', caseId)}
                className="bg-brand-navy inline-flex min-h-10 items-center rounded-md px-3 text-sm font-medium text-white"
            >
                {t('Open the MRI Safety Navigator')}
            </Link>
        </section>
    );
}

/** Administrative details of the case (version, MRN, passport): on demand, never in the header. */
function CaseDetails({ c, passport }: { c: CaseHeader; passport: Props['passport'] }) {
    const t = useT();
    return (
        <Panel title={t('Case details')} id="details-h">
            <dl className="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
                <div>
                    <dt className="text-muted-foreground text-xs">{t('Case version')}</dt>
                    <dd className="font-medium">v{c.version}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground text-xs">{t('Scheduled')}</dt>
                    <dd className="font-medium">{formatDateTime(c.scheduledAt)}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground text-xs">MRN</dt>
                    <dd className="font-medium">
                        {c.patient.mrn} {c.patient.synthetic && `(${t('synthetic')})`}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground text-xs">{t('Protocol')}</dt>
                    <dd className="font-medium">{c.protocol ? c.protocol.code : t('Not assigned')}</dd>
                </div>
            </dl>
            {c.patient.administrativeGender && (
                <p className="text-muted-foreground mt-2 text-xs">
                    {t('administrative gender')}: {c.patient.administrativeGender}
                    {c.patient.external === 'siim_fhir' && ` · ${t('imported from SIIM FHIR')}`}
                </p>
            )}
            {passport && (
                <p className="text-muted-foreground mt-2 flex items-center gap-1.5 text-xs">
                    <QrCode className="size-3.5" aria-hidden />
                    {t('Imaging Passport issued :date', { date: formatDateTime(passport.issuedAt) })}
                    {passport.redeemedAt
                        ? ` · ${t('redeemed :date', { date: formatDateTime(passport.redeemedAt) })}`
                        : passport.revoked
                          ? ` · ${t('revoked')}`
                          : passport.expired
                            ? ` · ${t('expired')}`
                            : ` · ${t('not yet redeemed')}`}
                </p>
            )}
        </Panel>
    );
}

/**
 * The next step, in one line: what this role can do now (workflow engine), or who acts next; the blockers from the
 * deterministic guard in words, one click away. Never several competing buttons: the action itself is in the work area.
 * Never "nothing for you" when the next actor is the viewer's own role: the nurse is sent to the screening checklist.
 */
function NextStep({
    actions,
    blockers,
    care,
    urgentOpen,
    role,
    roleLabel,
    pendingVerification,
    gatesOpen,
}: {
    urgentOpen: boolean;
    actions: WorkflowAction[];
    blockers: string[];
    care: CareTimelineData;
    role: string;
    roleLabel: string;
    pendingVerification: number;
    gatesOpen: boolean;
}) {
    const t = useT();
    const ready = actions.filter((a) => !a.blockedReason);
    const current = care.stages.find((s) => s.status === 'current' || s.status === 'blocked');
    // Owners are role labels (optionally "Label · Name"); compare the role part with the viewer's own role label.
    const ownTurn = !!current?.owner && !!roleLabel && current.owner.split(' · ')[0].trim() === roleLabel;
    const nurseReview = role === 'nurse' && (pendingVerification > 0 || ownTurn);
    const text = urgentOpen
        ? t('First: handle the urgent alert above.')
        : nurseReview
          ? t('Review patient screening')
          : ready.length > 0
            ? ready[0].label
            : ownTurn
              ? t('Your turn: see what is blocking the next action below.')
              : current?.owner
                ? t('Nothing for you right now. Next: :owner.', { owner: current.owner })
                : t('Nothing for you right now.');
    const link = urgentOpen
        ? null
        : nurseReview
          ? { href: '#facts-h', label: t('Go to the checklist') }
          : ready.length > 0 || ownTurn
            ? { href: '#actions-h', label: t('Go to the action') }
            : null;
    return (
        <section aria-labelledby="next-h" className="bg-brand-navy/[0.04] dark:bg-card rounded-xl border px-4 py-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p id="next-h" className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-sm">
                    <ArrowRight className={`size-4 shrink-0 ${urgentOpen ? 'text-red-700' : 'text-teal-700 dark:text-teal-300'}`} aria-hidden />
                    <span className="text-muted-foreground">{t('Next step')}:</span>
                    <strong className={urgentOpen ? 'text-red-800 dark:text-red-200' : ''}>{text}</strong>
                    {!urgentOpen && nurseReview && pendingVerification > 0 && (
                        <span className="text-muted-foreground text-xs">{t(':n patient answer(s) to verify', { n: pendingVerification })}</span>
                    )}
                </p>
                {link && (
                    <a href={link.href} className="text-brand-teal text-sm font-medium underline dark:text-teal-300">
                        {link.label}
                    </a>
                )}
            </div>
            {blockers.length > 0 && (
                <details className="mt-1" open={gatesOpen || undefined}>
                    <summary className="cursor-pointer text-xs font-medium text-red-800 dark:text-red-300">
                        <Ban className="mr-1 inline size-3.5" aria-hidden />
                        {t(':count safety gate(s) open (rules engine and workflow guard — not AI)', { count: blockers.length })}
                    </summary>
                    <ul className="mt-1 space-y-0.5 pl-5 text-xs">
                        {blockers.map((b, i) => (
                            <li key={i} className="list-disc">
                                {b}
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </section>
    );
}
