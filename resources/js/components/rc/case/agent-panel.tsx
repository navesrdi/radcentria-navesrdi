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

/**
 * A professional answer: the deterministic status and blockers first (rules engine, not AI), then Marie's
 * explanation, the facts, unknowns, the proposed next step, the need for human review and the sources that were
 * actually retrieved in this run.
 */
export function FinalAnswer({ final, evidence }: { final: AgentFinal; evidence: EvidenceCard[] }) {
    const t = useT();
    const byId = Object.fromEntries(evidence.map((e) => [e.id, e]));
    return (
        <div className="space-y-2 text-sm">
            {final.deterministic && (
                <div className="bg-muted/50 rounded-md border p-2 text-xs">
                    <p className="font-semibold">
                        {t('Clinical status from the rules engine (deterministic, not AI)')} ·{' '}
                        {t('case v:version', { version: final.deterministic.caseVersion })}
                    </p>
                    <p className="mt-0.5 flex flex-wrap items-center gap-1.5">
                        {t('Screening')}: <ScreeningPill status={final.deterministic.screeningStatus} />
                    </p>
                    {final.deterministic.blockers.length > 0 && (
                        <div className="mt-1">
                            <Section icon={FileWarning} title={t('Clinical blockers')} tone="alert">
                                <ul className="ml-4 list-disc">
                                    {final.deterministic.blockers.map((b, i) => (
                                        <li key={i}>{b}</li>
                                    ))}
                                </ul>
                            </Section>
                        </div>
                    )}
                </div>
            )}
            {!final.deterministic && final.screeningStatus && final.screeningStatus !== 'NOT_EVALUATED' && (
                <ScreeningPill status={final.screeningStatus} />
            )}

            <div>
                <p className="text-muted-foreground text-[11px] font-semibold tracking-wide uppercase">
                    {t("Marie's summary — not a clinical decision")}
                </p>
                <SafeMarkdown text={final.answer} />
            </div>

            {final.requiresClinicianReview && (
                <p className="flex items-center gap-1 text-xs font-semibold text-red-800 dark:text-red-300">
                    <ShieldAlert className="size-3.5" aria-hidden /> {t('Human review required: a clinician decides')}
                </p>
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
            {final.proposedNextStep && (
                <Section icon={ArrowRight} title={t('Proposed next step (for a human to take)')}>
                    {final.proposedNextStep}
                </Section>
            )}
            {!!final.evidenceReferences?.length && (
                <Section icon={BookOpen} title={t('Sources retrieved in this run (curated catalog; suggested by Marie, not yet reviewed by you)')}>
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
                    <p className="text-muted-foreground mt-0.5 text-[11px]">{t('Titles and sections are shown in their original language.')}</p>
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
                <UserCheck className="size-3" aria-hidden /> {t('Decisions are recorded only by authorized clinicians in the decision panel.')}
            </p>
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
                renderAnswer={(m) => (m.payload ? <FinalAnswer final={m.payload} evidence={evidence} /> : <SafeMarkdown text={m.body} />)}
                suggestions={suggestionsFor(role, t)}
                placeholder={t('Ask Marie about this case…')}
                emptyText={t(
                    'Ask about this case. Marie uses only this case, the approved protocol library and the curated evidence catalog, and shows every source.',
                )}
            />
        </Panel>
    );
}
