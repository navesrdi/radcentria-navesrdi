import { ResponseDetails, ResponseOrigin } from '@/components/rc/agent-trace';
import { Textarea } from '@/components/rc/fields';
import { CopyButton, MarieAvatar, MarieThinking } from '@/components/rc/marie';
import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { runAgent } from '@/lib/agent';
import { useT } from '@/lib/i18n';
import { type AgentRunState, type ChatMessage, type TraceStep } from '@/types/case';
import { AlertCircle, Send, UserRound } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';

/**
 * Marie's conversation, shared by every role. The message list is NOT a live region (polling would make screen
 * readers re-read it); instead a single polite status announces only Marie's newest reply, once.
 */
export function MarieChat({
    caseId,
    channel,
    messages,
    audience,
    renderAnswer,
    suggestions = [],
    placeholder,
    emptyText,
    onDone,
    maxHeight = 'max-h-[28rem]',
}: {
    caseId: number;
    channel: string;
    messages: ChatMessage[];
    audience: 'patient' | 'professional';
    renderAnswer: (m: ChatMessage) => ReactNode;
    suggestions?: string[];
    placeholder: string;
    emptyText?: string;
    onDone: () => void;
    maxHeight?: string;
}) {
    const t = useT();
    const inputId = useId();
    const [input, setInput] = useState('');
    const [run, setRun] = useState<AgentRunState | null>(null);
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [announce, setAnnounce] = useState('');
    const listRef = useRef<HTMLOListElement>(null);
    const lastAgentId = useRef<number | null>(null);
    const busy = pending !== null;

    // Announce only a genuinely new Marie reply (not the initial load, not polling refreshes).
    useEffect(() => {
        const latest = [...messages].reverse().find((m) => m.author === 'agent');
        if (latest && lastAgentId.current !== null && latest.id !== lastAgentId.current) {
            setAnnounce(t('Marie replied: :text', { text: latest.body.slice(0, 160) }));
        }
        lastAgentId.current = latest?.id ?? 0;
    }, [messages, t]);

    useEffect(() => {
        listRef.current?.scrollTo({ top: listRef.current.scrollHeight });
    }, [messages.length, pending]);

    const send = async (text: string) => {
        if (!text.trim() || busy) return;
        setPending(text);
        setInput('');
        setError(null);
        try {
            await runAgent(caseId, { channel, message: text }, setRun);
        } catch (e) {
            setError((e as Error).message || t('Marie is unavailable right now. Your care team can still help you.'));
        } finally {
            setPending(null);
            setRun(null);
            onDone();
        }
    };

    return (
        <div className="space-y-3">
            {messages.length === 0 && !pending && emptyText && (
                <div className="flex items-start gap-2">
                    <MarieAvatar size={28} />
                    <p className="bg-muted rounded-2xl rounded-tl-sm px-3 py-2 text-sm">{emptyText}</p>
                </div>
            )}
            <ol ref={listRef} className={`${maxHeight} space-y-3 overflow-y-auto pr-1`} aria-label={t('Conversation with Marie')}>
                {messages.map((m) => (
                    <li key={m.id} className={m.author === 'user' ? 'flex justify-end' : 'flex items-start gap-2'}>
                        {m.author === 'user' ? (
                            <div className="bg-brand-navy max-w-[85%] rounded-2xl rounded-br-sm px-3 py-2 text-sm break-words text-white">
                                <span className="sr-only">{t('You said:')} </span>
                                <UserRound className="mr-1 inline size-3.5 align-[-2px]" aria-hidden />
                                {m.body}
                            </div>
                        ) : (
                            <>
                                <MarieAvatar size={28} className="mt-0.5" />
                                <div className="bg-card min-w-0 flex-1 rounded-2xl rounded-tl-sm border px-3 py-2 text-sm" data-marie-answer>
                                    <div className="mb-1 flex flex-wrap items-center gap-1.5">
                                        <span className="text-xs font-semibold">Marie</span>
                                        <ResponseOrigin meta={m.payload?.meta} mode={m.payload?.mode} />
                                        {m.createdAt && <span className="text-muted-foreground text-[11px]">{formatDateTime(m.createdAt)}</span>}
                                    </div>
                                    {renderAnswer(m)}
                                    <div className="mt-1 flex flex-wrap items-center justify-between gap-1">
                                        {m.payload ? (
                                            <ResponseDetails
                                                meta={m.payload.meta}
                                                mode={m.payload.mode}
                                                trace={m.payload.trace as TraceStep[] | undefined}
                                                audience={audience}
                                                caseVersion={m.payload.deterministic?.caseVersion ?? null}
                                                ruleIds={(m.payload.deterministic?.blockers ?? [])
                                                    .map((b: string) => b.match(/\[([a-z0-9_.-]+)\]\s*$/i)?.[1])
                                                    .filter((x: string | undefined): x is string => !!x)}
                                            />
                                        ) : (
                                            <span />
                                        )}
                                        <CopyButton text={m.body} />
                                    </div>
                                </div>
                            </>
                        )}
                    </li>
                ))}
                {pending && (
                    <li className="flex justify-end">
                        <div className="bg-brand-navy max-w-[85%] rounded-2xl rounded-br-sm px-3 py-2 text-sm break-words text-white">{pending}</div>
                    </li>
                )}
            </ol>
            {busy && (
                <div className="space-y-1">
                    <MarieThinking
                        label={run && run.trace.length > 0 ? `${t('Marie is working…')} ${t(run.trace[run.trace.length - 1].label)}` : undefined}
                    />
                </div>
            )}
            {error && (
                <p
                    role="alert"
                    className="flex items-start gap-1.5 rounded-md bg-red-50 px-3 py-2 text-sm text-red-900 dark:bg-red-950 dark:text-red-100"
                >
                    <AlertCircle className="mt-0.5 size-4 shrink-0" aria-hidden /> {error}
                </p>
            )}
            {suggestions.length > 0 && (
                <div className="flex flex-wrap gap-1.5" role="group" aria-label={t('Suggested questions')}>
                    {suggestions.map((s) => (
                        <button
                            key={s}
                            type="button"
                            disabled={busy}
                            onClick={() => send(s)}
                            className="hover:bg-accent rounded-full border px-2.5 py-1 text-left text-xs disabled:opacity-50"
                        >
                            {s}
                        </button>
                    ))}
                </div>
            )}
            <form
                className="flex items-end gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    send(input);
                }}
            >
                <label htmlFor={inputId} className="sr-only">
                    {t('Message to Marie')}
                </label>
                <Textarea
                    id={inputId}
                    rows={2}
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    placeholder={placeholder}
                    maxLength={1000}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' && !e.shiftKey) {
                            e.preventDefault();
                            send(input);
                        }
                    }}
                />
                <Button type="submit" disabled={busy || !input.trim()} aria-label={t('Send')} className="h-11">
                    <Send className="size-4" aria-hidden />
                </Button>
            </form>
            <p className="sr-live" role="status" aria-live="polite">
                {announce}
            </p>
        </div>
    );
}
