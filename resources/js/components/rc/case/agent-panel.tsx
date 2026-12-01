import { AgentTrace, ModeBadge } from '@/components/rc/agent-trace';
import { Panel, Textarea } from '@/components/rc/fields';
import { ScreeningPill } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { runAgent } from '@/lib/agent';
import { type AgentFinal, type AgentRunState, type ChatMessage, type EvidenceCard, type TraceStep } from '@/types/case';
import { router } from '@inertiajs/react';
import { AlertTriangle, Bot, Send, ShieldAlert, UserRound } from 'lucide-react';
import { useEffect, useState } from 'react';

const suggestions: Record<string, string[]> = {
    technologist: [
        'Is this patient cleared for the CT-AP-IV protocol?',
        'What is unknown or conflicting in this case?',
        'What kVp should I use on our scanner?',
    ],
    nurse: ['What still needs verification before routing?', 'Summarize the prior reaction history.'],
    radiologist: ['Summarize the context, unknowns and sources for my review.', 'What changed since intake?'],
};

export function FinalAnswer({ final, evidence, mode }: { final: AgentFinal; evidence: EvidenceCard[]; mode?: string | null }) {
    const byId = Object.fromEntries(evidence.map((e) => [e.id, e]));
    return (
        <div className="space-y-2 text-sm">
            <div className="flex flex-wrap items-center gap-1.5">
                <ModeBadge mode={mode} />
                {final.requiresClinicianReview && (
                    <span className="inline-flex items-center gap-1 text-xs font-semibold text-red-700">
                        <ShieldAlert className="size-3.5" aria-hidden /> Requires clinician review
                    </span>
                )}
            </div>
            {final.deterministic && (
                <div className="rounded-md border bg-neutral-50 p-2 text-xs dark:bg-neutral-800/60">
                    <p className="font-semibold">From the rules engine (deterministic, not AI) · case v{final.deterministic.caseVersion}</p>
                    <p className="mt-0.5 flex items-center gap-1.5">
                        Screening: <ScreeningPill status={final.deterministic.screeningStatus} />
                    </p>
                    {final.deterministic.blockers.length > 0 && (
                        <ul className="mt-1 ml-4 list-disc text-red-800 dark:text-red-300">
                            {final.deterministic.blockers.map((b, i) => (
                                <li key={i}>{b}</li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
            {!final.deterministic && final.screeningStatus && final.screeningStatus !== 'NOT_EVALUATED' && (
                <ScreeningPill status={final.screeningStatus} />
            )}
            <div>
                {final.deterministic && (
                    <p className="text-muted-foreground text-[11px] font-semibold tracking-wide uppercase">
                        AI-generated explanation — not a clinical decision
                    </p>
                )}
                <p className="whitespace-pre-line">{final.answer}</p>
            </div>
            {!!final.relevantCaseFacts?.length && (
                <div>
                    <p className="text-xs font-semibold">Relevant case facts</p>
                    <ul className="ml-4 list-disc text-xs">
                        {final.relevantCaseFacts.map((f, i) => (
                            <li key={i}>{f}</li>
                        ))}
                    </ul>
                </div>
            )}
            {!!final.unknowns?.length && (
                <div>
                    <p className="text-xs font-semibold text-amber-800 dark:text-amber-300">Unknowns (not assumed negative)</p>
                    <ul className="ml-4 list-disc text-xs">
                        {final.unknowns.map((f, i) => (
                            <li key={i}>{f}</li>
                        ))}
                    </ul>
                </div>
            )}
            {final.proposedNextStep && (
                <p className="text-xs">
                    <span className="font-semibold">Proposed next step:</span> {final.proposedNextStep}
                </p>
            )}
            {!!final.evidenceReferences?.length && (
                <div>
                    <p className="text-xs font-semibold">Sources retrieved in this run (curated catalog; not reviewed by you yet)</p>
                    <ul className="text-xs">
                        {final.evidenceReferences.map((r, i) => (
                            <li key={i}>
                                <a href={byId[r.sourceId]?.url} target="_blank" rel="noopener noreferrer" className="text-brand-teal hover:underline">
                                    {byId[r.sourceId]?.title ?? r.sourceId}
                                </a>
                                {r.section && <span className="text-muted-foreground"> — {r.section}</span>}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {!!final.removedReferences && (
                <p className="flex items-center gap-1 text-xs font-medium text-amber-800">
                    <AlertTriangle className="size-3.5" aria-hidden /> {final.removedReferences} unverified reference(s) removed (not retrieved in
                    this run or not in the curated catalog).
                </p>
            )}
            {!!final.limitations?.length && <p className="text-muted-foreground text-xs">Limitations: {final.limitations.join(' ')}</p>}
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
    const [input, setInput] = useState('');
    const [run, setRun] = useState<AgentRunState | null>(null);
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const busy = run?.status === 'running' || pending !== null;

    const ask = async (text: string) => {
        if (!text.trim() || busy) return;
        setError(null);
        setPending(text);
        setInput('');
        try {
            await runAgent(caseId, { channel: role, message: text }, setRun);
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setPending(null);
            setRun(null);
            router.reload({ only: ['messages', 'timeline'] });
        }
    };

    const draftEscalation = async () => {
        setError(null);
        onDraftingChange(true);
        try {
            const r = await runAgent(caseId, { channel: role, mode: 'escalation_draft' }, setRun);
            if (r.final?.draft) onDraft({ ...r.final.draft, agentRunId: r.id });
            else setError('The assistant could not draft an escalation. Please write it manually.');
        } catch (e) {
            setError((e as Error).message);
        } finally {
            onDraftingChange(false);
            setRun(null);
            router.reload({ only: ['messages', 'timeline'] });
        }
    };

    useEffect(() => {
        if (canDraftEscalation) registerDraftTrigger(draftEscalation);
    });

    return (
        <Panel
            title={
                <span className="flex items-center gap-1.5">
                    <Bot className="size-4 text-teal-700" aria-hidden /> Case assistant
                </span>
            }
            id="agent-h"
            actions={<span className="text-muted-foreground text-xs">Shows its steps and sources · can abstain · never decides</span>}
        >
            <div className="space-y-3">
                {messages.length === 0 && !pending && (
                    <p className="text-muted-foreground text-sm">
                        Ask a question about this case. Answers use only this case, the approved protocol library and the curated evidence catalog.
                    </p>
                )}
                <ol className="space-y-3">
                    {messages.map((m) => (
                        <li key={m.id} className={m.author === 'user' ? 'flex justify-end' : ''}>
                            {m.author === 'user' ? (
                                <div className="bg-brand-navy max-w-[85%] rounded-lg px-3 py-2 text-sm text-white">
                                    <UserRound className="mr-1 inline size-3.5" aria-hidden />
                                    {m.body}
                                </div>
                            ) : (
                                <div className="space-y-2 rounded-lg border p-3">
                                    {m.payload?.trace && <AgentTrace steps={m.payload.trace as TraceStep[]} />}
                                    {m.payload ? (
                                        <FinalAnswer final={m.payload} evidence={evidence} mode={m.payload.mode} />
                                    ) : (
                                        <p className="text-sm">{m.body}</p>
                                    )}
                                </div>
                            )}
                        </li>
                    ))}
                    {pending && (
                        <li className="flex justify-end">
                            <div className="bg-brand-navy max-w-[85%] rounded-lg px-3 py-2 text-sm text-white">{pending}</div>
                        </li>
                    )}
                </ol>
                {run && <AgentTrace steps={run.trace} running={run.status === 'running'} />}
                {error && (
                    <p role="alert" className="text-sm text-red-700">
                        {error}
                    </p>
                )}
                <div className="flex flex-wrap gap-1.5">
                    {(suggestions[role] ?? []).map((s) => (
                        <button
                            key={s}
                            type="button"
                            disabled={busy}
                            onClick={() => ask(s)}
                            className="rounded-full border px-2.5 py-1 text-xs hover:bg-neutral-50 disabled:opacity-50 dark:hover:bg-neutral-800"
                        >
                            {s}
                        </button>
                    ))}
                </div>
                <form
                    className="flex items-end gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        ask(input);
                    }}
                >
                    <Textarea
                        rows={2}
                        value={input}
                        onChange={(e) => setInput(e.target.value)}
                        placeholder="Ask about this case…"
                        aria-label="Message to the case assistant"
                        maxLength={1000}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter' && !e.shiftKey) {
                                e.preventDefault();
                                ask(input);
                            }
                        }}
                    />
                    <Button type="submit" disabled={busy || !input.trim()} aria-label="Send">
                        <Send className="size-4" />
                    </Button>
                </form>
            </div>
        </Panel>
    );
}
