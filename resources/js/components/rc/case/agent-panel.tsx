import { Panel } from '@/components/rc/fields';
import { MarieHeader, SafeMarkdown, marieContextFor } from '@/components/rc/marie';
import { MarieChat } from '@/components/rc/marie-chat';
import { ScreeningPill } from '@/components/rc/status';
import { runAgent } from '@/lib/agent';
import { useT } from '@/lib/i18n';
import { type AgentFinal, type AgentRunState, type ChatMessage, type EvidenceCard } from '@/types/case';
import { router } from '@inertiajs/react';
import { AlertTriangle, ArrowRight, BookOpen, CircleHelp, FileWarning, ListChecks, ShieldAlert, UserCheck } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';

/** Context-aware suggested questions per role (never a question that asks Marie to decide). */
function suggestionsFor(role: string, t: (k: string) => string): string[] {
    switch (role) {
        case 'technologist':
            return [
                t('Is anything blocking acquisition for this protocol?'),
                t('What is unknown or conflicting in this case?'),
                t('What kVp should I use on our scanner?'),
            ];
        case 'nurse':
            return [t('What still needs verification before routing?'), t('Summarize the prior reaction history.')];
        case 'radiologist':
            return [t('Summarize the context, unknowns and sources for my review.'), t('What changed since intake?')];
        default:
            return [];
    }
}

/** Reusable block for a clinical answer section: icon + title + content, text-labeled (never color alone). */
function Section({
    icon: Icon,
    title,
    tone = 'default',
    children,
}: {
    icon: typeof ListChecks;
    title: string;
    tone?: 'default' | 'warn' | 'alert';
    children: ReactNode;
}) {
    const cls = tone === 'alert' ? 'text-red-800 dark:text-red-300' : tone === 'warn' ? 'text-amber-900 dark:text-amber-200' : '';
    return (
        <div>
            <p className={`flex items-center gap-1 text-xs font-semibold ${cls}`}>
                <Icon className="size-3.5" aria-hidden /> {title}
            </p>
            <div className="mt-0.5 text-xs">{children}</div>
        </div>
    );
}

/** Internal rule ids ("[renal.risk_without_recent_egfr]") belong in the technical audit, not in the conversation. */
export const stripRuleIds = (s: string) => s.replace(/\s*\[[a-z0-9_.-]+\]\s*$/i, '').trim();

/** Jump to a panel of the case page (existing, permission-checked functions; Marie never acts by herself). */
function jump(id: string) {
    const el = document.getElementById(id);
    if (!el) return;
    el.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
    (el.closest('section') ?? el).querySelector<HTMLElement>('button, textarea, input, select, a')?.focus({ preventScroll: true });
}

/**
 * A professional answer in three levels:
 *   1. the conversation — a direct answer, whether human review is needed, the next step and links to the place on
 *      the case page where a person acts (the case panels stay the official state; Marie does not repeat them);
 *   2. "Why this guidance?" — facts, unknowns, open items (without internal codes), sources and limitations;
 *   3. the technical audit (model, run, versions, validation, steps) lives in the message footer.
 */
export function FinalAnswer({ final, evidence, role }: { final: AgentFinal; evidence: EvidenceCard[]; role?: string }) {
    const t = useT();
    const byId = Object.fromEntries(evidence.map((e) => [e.id, e]));
    const [whyOpen, setWhyOpen] = useState(false);
    const blockers = (final.deterministic?.blockers ?? []).map(stripRuleIds);
    const urgent = blockers.some((b) => /urgent|urgente/i.test(b));
    const pending = blockers.length > 0 || !!final.unknowns?.length;
    const actions: { label: string; onClick: () => void }[] = [];
    if (urgent && (role === 'nurse' || role === 'radiologist' || role === 'technologist'))
        actions.push({ label: t('Record the assessment'), onClick: () => jump('urgent-panel') });
    if (pending) actions.push({ label: t('Review pending items'), onClick: () => jump(role === 'nurse' ? 'facts-h' : 'readiness-h') });
    if (role === 'radiologist' && pending) actions.push({ label: t('Go to the decision'), onClick: () => jump('actions-h') });
    if (role === 'technologist') actions.push({ label: t('See the protocol'), onClick: () => jump('protocol-h') });
    if (final.evidenceReferences?.length) actions.push({ label: t('See references'), onClick: () => setWhyOpen(true) });
    return (
        <div className="space-y-2 text-sm">
            <SafeMarkdown text={final.answer} />

            {final.requiresClinicianReview && (
                <p className="inline-flex items-center gap-1 rounded-full border border-red-300 px-2 py-0.5 text-xs font-semibold text-red-800 dark:border-red-700 dark:text-red-300">
                    <ShieldAlert className="size-3.5" aria-hidden /> {t('Human review required: a clinician decides')}
                </p>
            )}
            {final.proposedNextStep && (
                <p className="text-sm">
                    <ArrowRight className="mr-1 inline size-4 text-teal-700 dark:text-teal-300" aria-hidden />
                    <span className="font-semibold">{t('Next step')}:</span> {final.proposedNextStep}
                </p>
            )}
            {blockers.length > 0 && !final.proposedNextStep && (
                <p className="text-muted-foreground text-xs">
                    {t(':count open item(s) on this case. The case panels show the official status (rules engine, not AI).', {
                        count: blockers.length,
                    })}
                </p>
            )}
            {actions.length > 0 && (
                <div className="flex flex-wrap gap-1.5" role="group" aria-label={t('Actions')}>
                    {actions.map((a) => (
                        <button
                            key={a.label}
                            type="button"
                            onClick={a.onClick}
                            className="hover:bg-accent rounded-md border px-2.5 py-1 text-xs font-medium"
                        >
                            {a.label}
                        </button>
                    ))}
                </div>
            )}

            <details className="text-xs" open={whyOpen} onToggle={(e) => setWhyOpen((e.target as HTMLDetailsElement).open)}>
                <summary className="text-brand-teal cursor-pointer font-medium select-none dark:text-teal-300">{t('Why this guidance?')}</summary>
                <div className="mt-2 space-y-2">
                    {final.deterministic && (
                        <Section
                            icon={FileWarning}
                            title={t('Open items from the rules engine (deterministic, not AI)')}
                            tone={blockers.length ? 'alert' : 'default'}
                        >
                            <p className="flex flex-wrap items-center gap-1.5">
                                {t('Screening')}: <ScreeningPill status={final.deterministic.screeningStatus} />
                            </p>
                            {blockers.length > 0 && (
                                <ul className="mt-1 ml-4 list-disc">
                                    {blockers.map((b, i) => (
                                        <li key={i}>{b}</li>
                                    ))}
                                </ul>
                            )}
                        </Section>
                    )}
                    {!final.deterministic && final.screeningStatus && final.screeningStatus !== 'NOT_EVALUATED' && (
                        <ScreeningPill status={final.screeningStatus} />
                    )}
                    {!!final.relevantCaseFacts?.length && (
                        <Section icon={ListChecks} title={t('Relevant case facts')}>
                            <ul className="ml-4 list-disc">
                                {final.relevantCaseFacts.map((f, i) => (
                                    <li key={i}>{f}</li>
                                ))}
                            </ul>
                        </Section>
                    )}
                    {!!final.unknowns?.length && (
                        <Section icon={CircleHelp} title={t('Missing or unknown information (not assumed negative)')} tone="warn">
                            <ul className="ml-4 list-disc">
                                {final.unknowns.map((f, i) => (
                                    <li key={i}>{f}</li>
                                ))}
                            </ul>
                        </Section>
                    )}
                    {!!final.evidenceReferences?.length && (
                        <Section
                            icon={BookOpen}
                            title={t('Sources retrieved in this run (curated catalog; suggested by Marie, not yet reviewed by you)')}
                        >
                            <ul>
                                {final.evidenceReferences.map((r, i) => {
                                    const card = byId[r.sourceId];
                                    return (
                                        <li key={i}>
                                            <a
                                                href={card?.url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="text-brand-teal underline-offset-2 hover:underline dark:text-teal-300"
                                            >
                                                {card?.title ?? r.sourceId}
                                            </a>
                                            {card && (
                                                <span className="text-muted-foreground">
                                                    {' '}
                                                    ·{' '}
                                                    <span lang="en">
                                                        {card.organization} · {card.versionLabel}
                                                    </span>
                                                    {card.status !== 'REVIEWED' && ` · ${t('pending clinical review')}`}
                                                </span>
                                            )}
                                            {r.section && (
                                                <span className="text-muted-foreground">
                                                    {' '}
                                                    — {t('section')}: <span lang="en">{r.section}</span>
                                                </span>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                            <p className="text-muted-foreground mt-0.5 text-[11px]">
                                {t('Titles and sections are shown in their original language.')}
                            </p>
                        </Section>
                    )}
                    {!!final.removedReferences && (
                        <p className="flex items-center gap-1 text-xs font-medium text-amber-900 dark:text-amber-200">
                            <AlertTriangle className="size-3.5" aria-hidden />{' '}
                            {t(':count unverified reference(s) removed (not retrieved in this run or not in the curated catalog).', {
                                count: final.removedReferences,
                            })}
                        </p>
                    )}
                    {!!final.limitations?.length && (
                        <p className="text-muted-foreground text-xs">
                            {t('Limitations:')} {final.limitations.join(' ')}
                        </p>
                    )}
                    <p className="text-muted-foreground flex items-center gap-1 text-[11px]">
                        <UserCheck className="size-3" aria-hidden />{' '}
                        {t('Decisions are recorded only by authorized clinicians in the decision panel.')}
                    </p>
                </div>
            </details>
        </div>
    );
}

interface Props {
    caseId: number;
    role: string;
    messages: ChatMessage[];
    evidence: EvidenceCard[];
    canDraftEscalation: boolean;
    onDraft: (d: { reason: string; question: string; agentRunId: number | null }) => void;
    registerDraftTrigger: (fn: () => void) => void;
    onDraftingChange: (b: boolean) => void;
}

export function AgentPanel({ caseId, role, messages, evidence, canDraftEscalation, onDraft, registerDraftTrigger, onDraftingChange }: Props) {
    const t = useT();
    const [error, setError] = useState<string | null>(null);
    const [, setRun] = useState<AgentRunState | null>(null);
    const reload = () => router.reload({ only: ['messages', 'timeline'] });

    const draftEscalation = async () => {
        setError(null);
        onDraftingChange(true);
        try {
            const r = await runAgent(caseId, { channel: role, mode: 'escalation_draft' }, setRun);
            if (r.final?.draft) onDraft({ ...r.final.draft, agentRunId: r.id });
            else setError(t('Marie could not draft an escalation. Please write it manually.'));
        } catch (e) {
            setError((e as Error).message);
        } finally {
            onDraftingChange(false);
            setRun(null);
            reload();
        }
    };

    useEffect(() => {
        if (canDraftEscalation) registerDraftTrigger(draftEscalation);
    });

    return (
        <Panel
            title={<MarieHeader context={marieContextFor(role)} size={28} />}
            id="agent-h"
            actions={<span className="text-muted-foreground hidden text-xs sm:inline">{t('Shows sources · can abstain · never decides')}</span>}
        >
            {error && (
                <p role="alert" className="mb-2 text-sm text-red-800 dark:text-red-300">
                    {error}
                </p>
            )}
            <MarieChat
                caseId={caseId}
                channel={role}
                audience="professional"
                messages={messages}
                onDone={reload}
                renderAnswer={(m) => (m.payload ? <FinalAnswer final={m.payload} evidence={evidence} role={role} /> : <SafeMarkdown text={m.body} />)}
                suggestions={suggestionsFor(role, t)}
                placeholder={t('Ask Marie about this case…')}
                emptyText={t(
                    'Ask about this case. Marie uses only this case, the approved protocol library and the curated evidence catalog, and shows every source.',
                )}
            />
        </Panel>
    );
}
