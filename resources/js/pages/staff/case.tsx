import { ActionsPanel } from '@/components/rc/case/actions-panel';
import { AfterSignPanel, type AfterSignData } from '@/components/rc/case/aftersign-panel';
import { AgentPanel } from '@/components/rc/case/agent-panel';
import { ChangesSinceIntake, EscalationsAndDecisions } from '@/components/rc/case/decisions-panel';
import { FactsPanel } from '@/components/rc/case/facts-panel';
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
import { ArrowRight, Ban, Info, QrCode, RefreshCw, ShieldCheck } from 'lucide-react';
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
            actions={p.actions.filter((a) => a.name !== 'resolve_urgent_alert')}
            protocols={p.protocols}
            currentProtocolId={c.protocol?.id ?? null}
            evidence={p.evidence}
            reviewable={p.reviewable}
            role={role}
            escalationDraft={draft}
            drafting={drafting}
            onRequestDraft={hasEscalate ? () => draftRequest.current?.() : undefined}
        />
    );
    const orderPanel = (
        <Panel title={t('Imaging order & protocol')} id="protocol-h">
            <p className="text-sm">
                <span className="font-semibold">{t('Order')}:</span> {c.examName} · {c.modality} · {c.bodyRegion ?? t('region not recorded')} ·{' '}
                {c.contrast === 'none'
                    ? t('no contrast')
                    : c.contrast === 'iv_gadolinium'
                      ? t('IV gadolinium-based contrast')
                      : t('IV iodinated contrast')}
            </p>
            {p.orders.map((o) => (
                <div
                    key={o.id}
                    className={`mt-2 rounded-md border p-2 text-sm ${o.reviewRequired ? 'border-amber-500 bg-amber-50 dark:bg-amber-950' : ''}`}
                >
                    <p>
                        <span className="font-semibold">{t('Requisition')}:</span>{' '}
                        <Link className="underline" href={route('orders.show', o.id)}>
                            {o.reference}
                        </Link>{' '}
                        · {t(o.status.replace(/_/g, ' '))} · {t('version :n', { n: o.version })}
                        {o.baseProtocol ? ` · ${t('proposal')}: ${o.baseProtocol}` : ''}
                    </p>
                    <p lang="en" className="text-muted-foreground mt-0.5 line-clamp-2 text-xs" data-i18n-skip>
                        {o.rawText}
                    </p>
                    {o.reviewRequired && (
                        <p className="mt-1 font-medium text-amber-900 dark:text-amber-100">
                            {t('Changed after linking (:what): radiologist review required on the order page.', { what: o.reviewReason ?? '' })}
                        </p>
                    )}
                </div>
            ))}
            {c.protocol ? (
                <>
                    <p className="mt-2 text-sm font-semibold">
                        {c.protocol.code} — {c.protocol.name}
                    </p>
                    <p lang="en" className="text-muted-foreground mt-1 text-sm">
                        {c.protocol.indications}
                    </p>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {c.protocol.bodyRegion} · {t('Contrast')}:{' '}
                        {c.protocol.contrast === 'none'
                            ? t('none')
                            : c.protocol.contrast === 'iv_gadolinium'
                              ? t('IV gadolinium-based')
                              : t('IV iodinated')}{' '}
                        · {c.protocol.notes && t(c.protocol.notes)}
                    </p>
                    <p className="mt-1 text-xs font-medium text-amber-800 dark:text-amber-300">{t('Demo protocol — synthetic')}</p>
                </>
            ) : (
                <p className="text-muted-foreground mt-1 text-sm">{t('No protocol assigned yet.')}</p>
            )}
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

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Worklist'), href: '/worklist' },
                { title: `${c.patient.name} · ${c.reference}`, href: `/cases/${c.id}` },
            ]}
        >
            <Head title={`${c.patient.name} — ${c.examName}`} />
            <div className="flex flex-1 flex-col gap-4 p-4 lg:p-6">
                {/* Case header */}
                <header className="bg-card rounded-xl border p-4">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div>
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="text-lg font-semibold">{c.examName}</h1>
                                <StatusPill tone={c.stateTone}>{c.stateLabel}</StatusPill>
                                {c.isSandbox && (
                                    <span className="rounded bg-teal-100 px-1.5 py-0.5 text-xs font-medium text-teal-900 dark:bg-teal-900 dark:text-teal-50">
                                        {t('sandbox')}
                                    </span>
                                )}
                            </div>
                            <p className="text-muted-foreground mt-1 text-sm">
                                <strong className="text-foreground">{c.patient.name}</strong> · {c.patient.ageLabel} ·{' '}
                                {c.patient.sex === 'F' ? t('female') : c.patient.sex === 'M' ? t('male') : t('clinical sex not recorded')}
                                {c.patient.administrativeGender && ` (${t('administrative gender')}: ${c.patient.administrativeGender})`} · MRN{' '}
                                {c.patient.mrn} {c.patient.synthetic && `(${t('synthetic')})`}
                                {c.patient.external === 'siim_fhir' && ` · ${t('imported from SIIM FHIR')}`}
                            </p>
                            {c.indication && <p className="text-muted-foreground mt-0.5 text-sm">{c.indication}</p>}
                        </div>
                        <dl className="grid grid-cols-2 gap-x-6 gap-y-1 text-xs sm:grid-cols-4 lg:text-right">
                            <div>
                                <dt className="text-muted-foreground">{t('Case version')}</dt>
                                <dd className="font-semibold">
                                    {t('v')}
                                    {c.version}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">{t('Workflow')}</dt>
                                <dd className="font-semibold">{c.presetLabel}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">{t('Protocol')}</dt>
                                <dd className="font-semibold">{c.protocol ? c.protocol.code : t('Not assigned')}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">{t('Scheduled')}</dt>
                                <dd className="font-semibold">{formatDateTime(c.scheduledAt)}</dd>
                            </div>
                        </dl>
                    </div>
                    {p.passport && (
                        <p className="text-muted-foreground mt-2 flex items-center gap-1.5 text-xs">
                            <QrCode className="size-3.5" aria-hidden />
                            {t('Imaging Passport issued :date', { date: formatDateTime(p.passport.issuedAt) })}
                            {p.passport.redeemedAt
                                ? ` · ${t('redeemed :date', { date: formatDateTime(p.passport.redeemedAt) })}`
                                : p.passport.revoked
                                  ? ` · ${t('revoked')}`
                                  : p.passport.expired
                                    ? ` · ${t('expired')}`
                                    : ` · ${t('not yet redeemed')}`}
                        </p>
                    )}
                </header>

                <CareTimeline data={p.care} />
                <UrgentPanel caseId={c.id} version={baseVersion} locked={stale} data={p.urgent} />
                <PatientQuestionsPanel caseId={c.id} questions={p.patientQuestions} role={role} />
                <NextForYou
                    actions={p.actions.filter((a) => a.name !== 'resolve_urgent_alert')}
                    urgentOpen={p.urgent.active && role !== 'admin'}
                    blockers={p.blockers}
                    care={p.care}
                    roleLabel={auth.user.roleLabel}
                />
                {p.readiness && <ReadinessPanel rows={p.readiness} />}

                {p.case.modality === 'MR' && (
                    <section aria-labelledby="mri-link-h" className="rounded-xl border-2 border-sky-400 p-4">
                        <h2 id="mri-link-h" className="text-base font-semibold">
                            {t('MRI safety')}
                        </h2>
                        <p className="mt-1 text-sm">
                            {t(
                                'Implants, devices and metal are documented and verified in the MRI Safety Navigator (manual, structured, auditable).',
                            )}
                        </p>
                        <Link
                            href={route('mri.show', p.case.id)}
                            className="bg-brand-navy mt-2 inline-flex min-h-10 items-center rounded-md px-3 text-sm font-medium text-white"
                        >
                            {t('Open the MRI Safety Navigator')}
                        </Link>
                    </section>
                )}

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

                {p.blockers.length > 0 && ['technologist', 'radiologist'].includes(role) && (
                    <section className="bg-card rounded-lg border p-3 text-sm" aria-labelledby="gates-h">
                        <h2 id="gates-h" className="flex flex-wrap items-center gap-1.5 font-semibold">
                            <ShieldCheck className="size-4 text-teal-700 dark:text-teal-300" aria-hidden />{' '}
                            {t('Safety gates on the path to acquisition')}{' '}
                            <span className="text-muted-foreground text-xs font-normal">({t('rules engine and workflow guard — not AI')})</span>
                        </h2>
                        <ul className="mt-1 space-y-0.5">
                            {p.blockers.map((b, i) => (
                                <li key={i} className="flex items-start gap-1.5 text-xs text-red-800 dark:text-red-300">
                                    <Ban className="mt-0.5 size-3.5 shrink-0" aria-hidden /> <span className="sr-only">{t('Blocked')}: </span>
                                    {b}
                                </li>
                            ))}
                        </ul>
                    </section>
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
                        <aside className="flex min-w-0 flex-col gap-4" aria-label={t('Case facts')}>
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
                        <aside className="flex min-w-0 flex-col gap-4" aria-label={t('Case context')}>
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

/**
 * "What do I do now?": the actions this role can take right now (from the workflow engine), otherwise who acts
 * next. Blockers come from the deterministic guard. Marie is one click away.
 */
function NextForYou({
    actions,
    blockers,
    care,
    roleLabel,
    urgentOpen,
}: {
    urgentOpen: boolean;
    actions: WorkflowAction[];
    blockers: string[];
    care: CareTimelineData;
    roleLabel: string;
}) {
    const t = useT();
    const ready = actions.filter((a) => !a.blockedReason);
    const current = care.stages.find((s) => s.status === 'current' || s.status === 'blocked');
    return (
        <section
            aria-labelledby="next-h"
            className="bg-card flex flex-col gap-2 rounded-xl border p-3 text-sm sm:flex-row sm:items-center sm:justify-between"
        >
            <div className="min-w-0">
                <h2 id="next-h" className="font-semibold">
                    {t('What to do now')} <span className="text-muted-foreground font-normal">· {roleLabel}</span>
                </h2>
                {urgentOpen && (
                    <p className="font-medium text-red-800 dark:text-red-200">
                        <ArrowRight className="mr-1 inline size-4" aria-hidden />
                        {t('First: handle the urgent alert above.')}
                    </p>
                )}
                {ready.length > 0 ? (
                    <p>
                        <ArrowRight className="mr-1 inline size-4 text-teal-700 dark:text-teal-300" aria-hidden />
                        {ready.map((a) => a.label).join(' · ')}
                    </p>
                ) : (
                    <p className="text-muted-foreground">
                        {current?.owner ? t('Nothing for you right now. Next: :owner.', { owner: current.owner }) : t('Nothing for you right now.')}
                    </p>
                )}
                {blockers.length > 0 && (
                    <p className="text-xs text-red-800 dark:text-red-300">
                        {t(':count safety gate(s) open, listed below.', { count: blockers.length })}
                    </p>
                )}
            </div>
            <a
                href="#agent-h"
                className="hover:bg-accent inline-flex shrink-0 items-center gap-1.5 rounded-md border px-2.5 py-1.5 text-xs font-medium"
            >
                <MarieAvatar size={18} /> {t('Ask Marie about this case')}
            </a>
        </section>
    );
}
