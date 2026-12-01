import { AgentTrace, ModeBadge } from '@/components/rc/agent-trace';
import { EvidenceCardView } from '@/components/rc/evidence-card';
import { Textarea, TriChoice } from '@/components/rc/fields';
import { JourneyTracker } from '@/components/rc/journey';
import { UrgentBanner, formatDateTime, formatValue } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import PatientLayout from '@/layouts/patient-layout';
import { runAgent } from '@/lib/agent';
import { type AgentRunState, type ChatMessage, type EvidenceCard, type TraceStep } from '@/types/case';
import { Head, router, usePage, usePoll } from '@inertiajs/react';
import { Bot, CalendarClock, CheckCircle2, QrCode, RefreshCw, Send, Siren, Sparkles } from 'lucide-react';
import { useState } from 'react';

interface Question {
    key: string;
    label: string;
    question: string;
    type: 'tri' | 'text';
    required: boolean;
    value: string | null;
    source: string | null;
    confirmedByStaff: boolean;
}

interface Props {
    case: {
        id: number;
        reference: string;
        examName: string;
        scheduledAt: string | null;
        institution: string;
        state: string;
        stateLabel: string;
        version: number;
        contrast: string;
        patientName: string;
    };
    canEdit: boolean;
    questions: Question[];
    drafts: { id: number; key: string; label: string; value: string }[];
    journey: { steps: string[]; current: number; note: string | null; canceled: boolean };
    urgent: boolean;
    urgentAlert: { raisedAt: string | null; source: string } | null;
    prep: EvidenceCard[];
    prepAllReviewed: boolean;
    aftersign: {
        reportStatus: 'pending' | 'in_progress' | 'signed_not_released' | 'available';
        report: { version: number; status: string; body: string; releasedAt: string | null; newerVersionPending: boolean } | null;
        nextSteps: {
            id: number;
            kindLabel: string;
            message: string;
            communicatedAt: string | null;
            acknowledgedAt: string | null;
            dueDate: string | null;
            resolved: boolean;
            amended: boolean;
        }[];
    } | null;
    messages: ChatMessage[];
    passport: { status: string; code: string | null; expiresAt: string | null; qrSvg: string | null } | null;
    [key: string]: unknown;
}

function PatientChat({ caseId, messages, onDone }: { caseId: number; messages: ChatMessage[]; onDone: () => void }) {
    const [input, setInput] = useState('');
    const [run, setRun] = useState<AgentRunState | null>(null);
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const busy = pending !== null;

    const send = async (text: string) => {
        if (!text.trim() || busy) return;
        setPending(text);
        setInput('');
        setError(null);
        try {
            await runAgent(caseId, { channel: 'patient', message: text }, setRun);
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setPending(null);
            setRun(null);
            onDone();
        }
    };

    return (
        <div className="space-y-3">
            <ol className="max-h-96 space-y-2 overflow-auto" aria-live="polite">
                {messages.map((m) => (
                    <li key={m.id} className={m.author === 'user' ? 'flex justify-end' : 'flex'}>
                        <div
                            className={
                                m.author === 'user'
                                    ? 'bg-brand-navy max-w-[85%] rounded-2xl rounded-br-sm px-3 py-2 text-sm text-white'
                                    : 'max-w-[90%] rounded-2xl rounded-bl-sm bg-neutral-100 px-3 py-2 text-sm dark:bg-neutral-800'
                            }
                        >
                            {m.author === 'agent' && m.payload?.mode && (
                                <div className="mb-1">
                                    <ModeBadge mode={m.payload.mode} />
                                </div>
                            )}
                            <p className="whitespace-pre-line">{m.body}</p>
                            {m.author === 'agent' && !!m.payload?.nextSteps?.length && (
                                <ul className="mt-1 ml-4 list-disc text-xs">
                                    {m.payload.nextSteps.map((s, i) => (
                                        <li key={i}>{s}</li>
                                    ))}
                                </ul>
                            )}
                            {m.author === 'agent' && m.payload?.trace && (
                                <details className="mt-1">
                                    <summary className="text-muted-foreground cursor-pointer text-[11px]">How this answer was made</summary>
                                    <AgentTrace steps={m.payload.trace as TraceStep[]} />
                                </details>
                            )}
                        </div>
                    </li>
                ))}
                {pending && (
                    <li className="flex justify-end">
                        <div className="bg-brand-navy max-w-[85%] rounded-2xl rounded-br-sm px-3 py-2 text-sm text-white">{pending}</div>
                    </li>
                )}
            </ol>
            {run && <AgentTrace steps={run.trace} running={run.status === 'running'} />}
            {error && (
                <p role="alert" className="text-sm text-red-700">
                    {error}
                </p>
            )}
            <form
                className="flex items-end gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    send(input);
                }}
            >
                <Textarea
                    rows={2}
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    placeholder="Type your answer or a question…"
                    aria-label="Message to the assistant"
                    maxLength={1000}
                />
                <Button type="submit" disabled={busy || !input.trim()} aria-label="Send" className="h-11">
                    <Send className="size-4" />
                </Button>
            </form>
        </div>
    );
}

export default function PatientCase() {
    const p = usePage<Props>().props;
    const c = p.case;
    const [saving, setSaving] = useState<string | null>(null);
    usePoll(10000, { only: ['case', 'journey', 'passport', 'urgent', 'urgentAlert'] });

    const answered = p.questions.filter((q) => q.required && q.value !== null).length;
    const required = p.questions.filter((q) => q.required).length;
    const reload = () => router.reload({ only: ['messages', 'questions', 'drafts', 'urgent', 'urgentAlert', 'case'] });

    const confirmDraft = (id: number, accept: boolean) => {
        setSaving(`draft-${id}`);
        router.post(route('patient.drafts.confirm', [c.id, id]), { accept }, { preserveScroll: true, onFinish: () => setSaving(null) });
    };

    const save = (key: string, value: string) => {
        setSaving(key);
        router.post(
            route('patient.intake', c.id),
            { version: c.version, items: [{ key, value }] },
            { preserveScroll: true, onFinish: () => setSaving(null) },
        );
    };

    return (
        <PatientLayout>
            <Head title="My exam" />

            <UrgentButton caseId={c.id} active={p.urgent} raisedAt={p.urgentAlert?.raisedAt ?? null} />
            {p.urgent && <UrgentBanner />}

            <section className="rounded-xl border bg-white p-4 dark:bg-neutral-900" aria-labelledby="exam-h">
                <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">Your upcoming exam</p>
                <h1 id="exam-h" className="mt-1 text-xl font-semibold">
                    {c.examName}
                </h1>
                <p className="text-muted-foreground mt-1 flex items-center gap-1.5 text-sm">
                    <CalendarClock className="size-4" aria-hidden /> {formatDateTime(c.scheduledAt)} · {c.institution}
                </p>
                <p className="mt-2 text-sm">{c.stateLabel}</p>
            </section>

            <JourneyTracker {...p.journey} />

            {p.canEdit ? (
                <>
                    <section className="rounded-xl border bg-white p-4 dark:bg-neutral-900" aria-labelledby="chat-h">
                        <h2 id="chat-h" className="flex items-center gap-1.5 text-base font-semibold">
                            <Bot className="size-5 text-teal-700" aria-hidden /> Pre-screening assistant
                        </h2>
                        <p className="text-muted-foreground mb-3 text-sm">
                            Chat in your own words — your answers fill in the checklist below. You can also answer the checklist directly. The
                            assistant cannot clear you for the exam; your care team reviews everything.
                        </p>
                        <PatientChat caseId={c.id} messages={p.messages} onDone={reload} />
                    </section>

                    {p.drafts.length > 0 && (
                        <section className="rounded-xl border-2 border-teal-300 bg-teal-50 p-4 dark:bg-teal-950" aria-labelledby="drafts-h">
                            <h2 id="drafts-h" className="flex items-center gap-1.5 text-sm font-semibold">
                                <Sparkles className="size-4" aria-hidden /> Please confirm what the assistant understood
                            </h2>
                            <ul className="mt-2 space-y-2">
                                {p.drafts.map((d) => (
                                    <li
                                        key={d.id}
                                        className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-white p-2 text-sm dark:bg-neutral-900"
                                    >
                                        <span>
                                            <span className="font-medium">{d.label}:</span> {formatValue(d.value)}
                                        </span>
                                        <span className="flex gap-1.5">
                                            <Button size="sm" disabled={saving !== null} onClick={() => confirmDraft(d.id, true)}>
                                                That's right
                                            </Button>
                                            <Button size="sm" variant="outline" disabled={saving !== null} onClick={() => confirmDraft(d.id, false)}>
                                                Not right
                                            </Button>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    <section className="rounded-xl border bg-white p-4 dark:bg-neutral-900" aria-labelledby="check-h">
                        <div className="flex items-center justify-between">
                            <h2 id="check-h" className="text-base font-semibold">
                                Your pre-screening checklist
                            </h2>
                            <span className="text-muted-foreground text-xs" aria-live="polite">
                                {answered} of {required} answered
                            </span>
                        </div>
                        <ol className="mt-3 space-y-4">
                            {p.questions.map((q, i) => (
                                <li key={q.key}>
                                    <p className="text-sm font-medium">
                                        {i + 1}. {q.question}
                                        {!q.required && <span className="text-muted-foreground font-normal"> (optional)</span>}
                                    </p>
                                    <div className="mt-1.5">
                                        {q.type === 'tri' ? (
                                            <TriChoice name={q.label} value={q.value} onChange={(v) => save(q.key, v)} disabled={saving !== null} />
                                        ) : (
                                            <TextAnswer q={q} onSave={(v) => save(q.key, v)} disabled={saving !== null} />
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ol>
                    </section>

                    <section className="rounded-xl border bg-white p-4 dark:bg-neutral-900">
                        <h2 className="text-base font-semibold">Review & submit</h2>
                        <p className="text-muted-foreground mt-1 text-sm">
                            Answer every question — “I don't know” is a fine answer. After you submit, a nurse will check your answers with you.
                        </p>
                        <Button
                            className="mt-3 h-11 w-full text-base"
                            disabled={answered < required}
                            onClick={() =>
                                router.post(route('cases.action', [c.id, 'submit_intake']), { version: c.version }, { preserveScroll: true })
                            }
                        >
                            <CheckCircle2 className="size-5" /> Submit pre-screening
                        </Button>
                    </section>
                </>
            ) : (
                <>
                    {p.passport && (
                        <section
                            className="rounded-xl border-2 border-teal-500 bg-white p-4 text-center dark:bg-neutral-900"
                            aria-labelledby="passport-h"
                        >
                            <h2 id="passport-h" className="flex items-center justify-center gap-1.5 text-base font-semibold">
                                <QrCode className="size-5" aria-hidden /> Your Imaging Passport
                            </h2>
                            <p className="text-muted-foreground mt-1 text-sm">
                                Show this at the front desk. It contains no personal or medical information.
                            </p>
                            {p.passport.status === 'active' && p.passport.qrSvg ? (
                                <>
                                    <div
                                        className="mx-auto mt-3 w-56 rounded-lg bg-white p-2"
                                        role="img"
                                        aria-label="Imaging Passport QR code"
                                        dangerouslySetInnerHTML={{ __html: p.passport.qrSvg }}
                                    />
                                    <p className="mt-2 font-mono text-lg font-bold tracking-wider">{p.passport.code}</p>
                                    <p className="text-muted-foreground text-xs">Manual code · expires {formatDateTime(p.passport.expiresAt)}</p>
                                    <div className="mt-3 flex justify-center gap-2">
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => router.delete(route('patient.passport.revoke', c.id), { preserveScroll: true })}
                                        >
                                            Revoke
                                        </Button>
                                    </div>
                                </>
                            ) : (
                                <div className="mt-3">
                                    <p className="text-sm">
                                        {p.passport.status === 'redeemed'
                                            ? 'Your passport was scanned by the staff. Thank you!'
                                            : 'No active passport on this device (expired, revoked or shown on another device).'}
                                    </p>
                                    <Button
                                        className="mt-2"
                                        size="sm"
                                        onClick={() => router.post(route('patient.passport.issue', c.id), {}, { preserveScroll: true })}
                                    >
                                        <RefreshCw className="size-4" /> Issue a new passport
                                    </Button>
                                </div>
                            )}
                        </section>
                    )}

                    <section className="rounded-xl border bg-white p-4 dark:bg-neutral-900">
                        <h2 className="text-base font-semibold">Your answers</h2>
                        <p className="text-muted-foreground text-sm">
                            Submitted — still subject to verification and clinician review. Tell the staff about any change.
                        </p>
                        <ul className="mt-2 divide-y text-sm">
                            {p.questions.map((q) => (
                                <li key={q.key} className="flex justify-between gap-2 py-1.5">
                                    <span>{q.label}</span>
                                    <span className="text-right font-medium">
                                        {q.type === 'text' ? (q.value ? 'Provided' : '—') : formatValue(q.value)}
                                        {q.confirmedByStaff && <span className="block text-[11px] font-normal text-teal-700">checked by staff</span>}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>

                    <section className="rounded-xl border bg-white p-4 dark:bg-neutral-900" aria-labelledby="qa-h">
                        <h2 id="qa-h" className="flex items-center gap-1.5 text-base font-semibold">
                            <Bot className="size-5 text-teal-700" aria-hidden /> Questions about your exam
                        </h2>
                        <PatientChat caseId={c.id} messages={p.messages} onDone={reload} />
                    </section>
                </>
            )}

            {p.aftersign && ['ACQUISITION_COMPLETE', 'COMPLETE'].includes(c.state) && <AfterYourScan data={p.aftersign} />}

            <section aria-labelledby="prep-h" className="space-y-2">
                <h2 id="prep-h" className="text-base font-semibold">
                    {p.prepAllReviewed
                        ? 'How to prepare (reviewed general information)'
                        : 'General preparation information — draft, not yet clinically reviewed'}
                </h2>
                <p className="text-muted-foreground text-sm">
                    This is general background, not instructions for you personally.
                    {!p.prepAllReviewed && ' It has not been reviewed by a clinician yet.'} Always follow the instructions your imaging center gives
                    you.
                </p>
                {p.prep.map((e) => (
                    <EvidenceCardView key={e.id} card={e} />
                ))}
            </section>
        </PatientLayout>
    );
}

function TextAnswer({ q, onSave, disabled }: { q: Question; onSave: (v: string) => void; disabled: boolean }) {
    const [v, setV] = useState(q.value ?? '');
    return (
        <div className="space-y-1.5">
            <Textarea rows={2} value={v} onChange={(e) => setV(e.target.value)} aria-label={q.label} maxLength={1000} />
            <Button size="sm" variant="outline" disabled={disabled || !v.trim() || v === q.value} onClick={() => onSave(v)}>
                Save answer
            </Button>
        </div>
    );
}

/** Always-visible urgent button: works without the chat, the AI or any message limit. */
function UrgentButton({ caseId, active, raisedAt }: { caseId: number; active: boolean; raisedAt: string | null }) {
    const [busy, setBusy] = useState(false);
    const raise = () => {
        if (!window.confirm('Send an urgent alert to your care team now? If you are in danger, call your local emergency number first.')) return;
        setBusy(true);
        router.post(route('patient.urgent', caseId), {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    return (
        <div className="sticky top-0 z-30 -mx-1 rounded-lg border border-red-300 bg-white/95 p-2 shadow-sm backdrop-blur dark:border-red-800 dark:bg-neutral-900/95">
            <div className="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    onClick={raise}
                    disabled={busy}
                    className="inline-flex items-center gap-1.5 rounded-md bg-red-700 px-3 py-2 text-sm font-bold text-white hover:bg-red-800 focus-visible:ring-2 focus-visible:ring-red-500 focus-visible:ring-offset-2 focus-visible:outline-none disabled:opacity-60"
                >
                    <Siren className="size-4" aria-hidden /> {busy ? 'Sending…' : 'I have symptoms now'}
                </button>
                <p className="min-w-0 flex-1 text-xs text-neutral-700 dark:text-neutral-300">
                    {active
                        ? `Urgent alert active${raisedAt ? ` since ${formatDateTime(raisedAt)}` : ''}: your care team has been notified.`
                        : 'Trouble breathing, chest pain, swelling or feeling faint? Press to alert your care team.'}{' '}
                    This app does not replace emergency services: in an emergency call your local emergency number (for example 911 in the US, 192 in
                    Brazil).
                </p>
            </div>
        </div>
    );
}

const reportStatusText = {
    pending: 'Your report is being prepared.',
    in_progress: 'Your report is being prepared.',
    signed_not_released: "Your report is complete. Your care team will share it with you according to your imaging center's policy.",
    available: 'Your report is available below.',
};

/** After the scan: report status, the released report, and clinician-approved next steps only. */
function AfterYourScan({ data }: { data: NonNullable<Props['aftersign']> }) {
    const [busy, setBusy] = useState<number | null>(null);
    return (
        <section aria-labelledby="after-h" className="space-y-3 rounded-xl border bg-white p-4 dark:bg-neutral-900">
            <h2 id="after-h" className="text-base font-semibold">
                After your scan
            </h2>
            <p className="text-sm">{reportStatusText[data.reportStatus]}</p>
            {data.nextSteps.length > 0 && (
                <div className="space-y-2">
                    <p className="text-sm font-semibold">Next steps from your care team</p>
                    {data.nextSteps.map((n) => (
                        <div key={n.id} className="rounded-lg border border-teal-300 bg-teal-50 p-3 text-sm dark:bg-teal-950">
                            <p>{n.message}</p>
                            {n.dueDate && <p className="mt-1 text-xs">Suggested by: {n.dueDate}</p>}
                            {n.amended && (
                                <p className="mt-1 text-xs font-semibold">
                                    Your report was updated after this message. Your care team will contact you if anything changes.
                                </p>
                            )}
                            {n.acknowledgedAt ? (
                                <p className="mt-2 text-xs text-teal-900 dark:text-teal-100">
                                    You confirmed you read this on {formatDateTime(n.acknowledgedAt)}.
                                </p>
                            ) : (
                                <Button
                                    size="sm"
                                    className="mt-2"
                                    disabled={busy !== null}
                                    onClick={() => {
                                        setBusy(n.id);
                                        router.post(
                                            route('followups.transition', [n.id, 'acknowledge-patient']),
                                            {},
                                            { preserveScroll: true, onFinish: () => setBusy(null) },
                                        );
                                    }}
                                >
                                    I have read this
                                </Button>
                            )}
                        </div>
                    ))}
                </div>
            )}
            {data.report && (
                <details className="text-sm">
                    <summary className="cursor-pointer font-medium">Read your report (version {data.report.version})</summary>
                    <pre className="bg-muted/40 mt-2 rounded-md border p-2 text-xs whitespace-pre-wrap">{data.report.body}</pre>
                    <p className="text-muted-foreground mt-1 text-xs">
                        Reports use medical language. Your doctor will explain what it means for you.
                    </p>
                </details>
            )}
        </section>
    );
}
