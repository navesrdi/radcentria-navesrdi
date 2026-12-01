import { EvidenceCardView } from '@/components/rc/evidence-card';
import { Textarea, TriChoice } from '@/components/rc/fields';
import { CareTimeline, type CareTimelineData } from '@/components/rc/journey';
import { MarieHeader, SafeMarkdown } from '@/components/rc/marie';
import { MarieChat } from '@/components/rc/marie-chat';
import { UrgentBanner, formatDate, formatDateTime, formatValue } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import PatientLayout from '@/layouts/patient-layout';
import { useT } from '@/lib/i18n';
import { type ChatMessage, type EvidenceCard } from '@/types/case';
import { Head, router, usePage, usePoll } from '@inertiajs/react';
import { CalendarClock, Check, CheckCircle2, Circle, Copy, QrCode, RefreshCw, Siren, Sparkles } from 'lucide-react';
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
    care: CareTimelineData;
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

function PatientAnswer({ m }: { m: ChatMessage }) {
    const t = useT();
    return (
        <>
            <SafeMarkdown text={m.body} />
            {!!m.payload?.nextSteps?.length && (
                <div className="mt-2">
                    <p className="text-xs font-semibold">{t('What you can do next')}</p>
                    <ul className="mt-0.5 ml-4 list-disc text-xs">
                        {m.payload.nextSteps.map((s, i) => (
                            <li key={i}>{s}</li>
                        ))}
                    </ul>
                </div>
            )}
        </>
    );
}

export default function PatientCase() {
    const t = useT();
    const p = usePage<Props>().props;
    const c = p.case;
    const [saving, setSaving] = useState<string | null>(null);
    usePoll(10000, { only: ['case', 'care', 'passport', 'urgent', 'urgentAlert', 'aftersign'] });

    const answered = p.questions.filter((q) => q.required && q.value !== null).length;
    const required = p.questions.filter((q) => q.required).length;
    const reload = () => router.reload({ only: ['messages', 'questions', 'drafts', 'urgent', 'urgentAlert', 'case', 'care'] });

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

    const suggestions = p.canEdit
        ? [t('What happens during a CT scan with contrast?'), t('Why do you ask about kidney problems?'), t("I'm not sure about one of the answers.")]
        : [t('How should I prepare for my exam?'), t('What should I bring?'), t('Who can I talk to about my results?')];

    return (
        <PatientLayout>
            <Head title={t('My exam')} />

            <UrgentButton caseId={c.id} active={p.urgent} raisedAt={p.urgentAlert?.raisedAt ?? null} />
            {p.urgent && <UrgentBanner />}

            <section className="bg-card rounded-xl border p-4" aria-labelledby="exam-h">
                <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">{t('Your upcoming exam')}</p>
                <h1 id="exam-h" className="mt-1 text-xl font-semibold">
                    {c.examName}
                </h1>
                <p className="text-muted-foreground mt-1 flex flex-wrap items-center gap-1.5 text-sm">
                    <CalendarClock className="size-4" aria-hidden /> {formatDateTime(c.scheduledAt)} · {c.institution}
                </p>
                <p className="mt-2 text-sm">{c.stateLabel}</p>
            </section>

            <CareTimeline data={p.care} title={t('Your imaging journey')} />

            {p.canEdit ? (
                <>
                    <section className="bg-card rounded-xl border p-4" aria-labelledby="chat-h">
                        <h2 id="chat-h" className="text-base font-semibold">
                            <MarieHeader context="patient" />
                        </h2>
                        <p className="text-muted-foreground mt-2 mb-3 text-sm">
                            {t(
                                'Chat in your own words: your answers fill in the checklist below, and you confirm each one. You can also answer the checklist directly. Marie cannot clear you for the exam; your care team reviews everything.',
                            )}
                        </p>
                        <MarieChat
                            caseId={c.id}
                            channel="patient"
                            audience="patient"
                            messages={p.messages}
                            onDone={reload}
                            renderAnswer={(m) => <PatientAnswer m={m} />}
                            suggestions={suggestions}
                            placeholder={t('Type your answer or a question…')}
                            emptyText={t(
                                "Hi, I'm Marie. I'm here to help you navigate your imaging care journey. Shall we go through your pre-screening questions?",
                            )}
                        />
                    </section>

                    {p.drafts.length > 0 && (
                        <section className="rounded-xl border-2 border-teal-300 bg-teal-50 p-4 dark:bg-teal-950" aria-labelledby="drafts-h">
                            <h2 id="drafts-h" className="flex items-center gap-1.5 text-sm font-semibold">
                                <Sparkles className="size-4" aria-hidden /> {t('Please confirm what Marie understood')}
                            </h2>
                            <p className="mt-1 text-xs">{t('Nothing counts until you confirm it.')}</p>
                            <ul className="mt-2 space-y-2">
                                {p.drafts.map((d) => (
                                    <li key={d.id} className="bg-card flex flex-wrap items-center justify-between gap-2 rounded-lg p-2 text-sm">
                                        <span>
                                            <span className="font-medium">{d.label}:</span> {formatValue(d.value)}
                                        </span>
                                        <span className="flex gap-1.5">
                                            <Button size="sm" disabled={saving !== null} onClick={() => confirmDraft(d.id, true)}>
                                                {t("That's right")}
                                            </Button>
                                            <Button size="sm" variant="outline" disabled={saving !== null} onClick={() => confirmDraft(d.id, false)}>
                                                {t('Not right')}
                                            </Button>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    <section className="bg-card rounded-xl border p-4" aria-labelledby="check-h">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 id="check-h" className="text-base font-semibold">
                                {t('Your pre-screening checklist')}
                            </h2>
                            <span className="text-muted-foreground text-xs" aria-live="polite">
                                {t(':answered of :required answered', { answered, required })}
                            </span>
                        </div>
                        <ol className="mt-3 space-y-4">
                            {p.questions.map((q, i) => (
                                <li key={q.key}>
                                    <p className="text-sm font-medium" id={`q-${q.key}`}>
                                        {i + 1}. {q.question}
                                        {!q.required && <span className="text-muted-foreground font-normal"> ({t('optional')})</span>}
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

                    <section className="bg-card rounded-xl border p-4" aria-labelledby="submit-h">
                        <h2 id="submit-h" className="text-base font-semibold">
                            {t('Review & submit')}
                        </h2>
                        <p className="text-muted-foreground mt-1 text-sm">
                            {t(
                                'Answer every question: "I don\'t know" is a fine answer. After you submit, a nurse will check your answers with you.',
                            )}
                        </p>
                        <Button
                            className="mt-3 h-11 w-full text-base"
                            disabled={answered < required}
                            onClick={() =>
                                router.post(route('cases.action', [c.id, 'submit_intake']), { version: c.version }, { preserveScroll: true })
                            }
                        >
                            <CheckCircle2 className="size-5" aria-hidden /> {t('Submit pre-screening')}
                        </Button>
                        {answered < required && (
                            <p className="text-muted-foreground mt-1 text-xs">
                                {t(':count questions still need an answer.', { count: required - answered })}
                            </p>
                        )}
                    </section>
                </>
            ) : (
                <>
                    {p.passport && <PassportCard caseId={c.id} passport={p.passport} />}

                    <section className="bg-card rounded-xl border p-4" aria-labelledby="answers-h">
                        <h2 id="answers-h" className="text-base font-semibold">
                            {t('Your answers')}
                        </h2>
                        <p className="text-muted-foreground text-sm">
                            {t('Submitted, and still subject to verification and clinician review. Tell the staff about any change.')}
                        </p>
                        <ul className="mt-2 divide-y text-sm">
                            {p.questions.map((q) => (
                                <li key={q.key} className="flex justify-between gap-2 py-1.5">
                                    <span>{q.label}</span>
                                    <span className="text-right font-medium">
                                        {q.type === 'text' ? (q.value ? t('Provided') : '—') : formatValue(q.value)}
                                        {q.confirmedByStaff && (
                                            <span className="block text-[11px] font-normal text-teal-800 dark:text-teal-300">
                                                <Check className="inline size-3" aria-hidden /> {t('checked by staff')}
                                            </span>
                                        )}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>

                    <section className="bg-card rounded-xl border p-4" aria-labelledby="qa-h">
                        <h2 id="qa-h" className="mb-2 text-base font-semibold">
                            <MarieHeader context="patient" />
                        </h2>
                        <MarieChat
                            caseId={c.id}
                            channel="patient"
                            audience="patient"
                            messages={p.messages}
                            onDone={reload}
                            renderAnswer={(m) => <PatientAnswer m={m} />}
                            suggestions={suggestions}
                            placeholder={t('Ask a question about your exam…')}
                            emptyText={t(
                                "Hi, I'm Marie. I can explain what to expect. For anything about your own care, your care team is the right contact.",
                            )}
                        />
                    </section>
                </>
            )}

            {p.aftersign && ['ACQUISITION_COMPLETE', 'COMPLETE'].includes(c.state) && <AfterYourScan data={p.aftersign} />}

            <section aria-labelledby="prep-h" className="space-y-2">
                <h2 id="prep-h" className="text-base font-semibold">
                    {p.prepAllReviewed
                        ? t('How to prepare (reviewed general information)')
                        : t('General preparation information: draft, not yet clinically reviewed')}
                </h2>
                <p className="text-muted-foreground text-sm">
                    {t('This is general background, not instructions for you personally.')}{' '}
                    {!p.prepAllReviewed && t('It has not been reviewed by a clinician yet.')}{' '}
                    {t('Always follow the instructions your imaging center gives you.')}
                </p>
                {p.prep.map((e) => (
                    <EvidenceCardView key={e.id} card={e} />
                ))}
            </section>
        </PatientLayout>
    );
}

function TextAnswer({ q, onSave, disabled }: { q: Question; onSave: (v: string) => void; disabled: boolean }) {
    const t = useT();
    const [v, setV] = useState(q.value ?? '');
    return (
        <div className="space-y-1.5">
            <Textarea rows={2} value={v} onChange={(e) => setV(e.target.value)} aria-labelledby={`q-${q.key}`} maxLength={1000} />
            <Button size="sm" variant="outline" disabled={disabled || !v.trim() || v === q.value} onClick={() => onSave(v)}>
                {t('Save answer')}
            </Button>
        </div>
    );
}

/**
 * Imaging Passport. Accessible alternative to the QR: the manual code is shown large, read character by character
 * to screen readers, and can be copied. Authentication, authorization and expiry are unchanged (staff redeem it).
 */
function PassportCard({ caseId, passport }: { caseId: number; passport: NonNullable<Props['passport']> }) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    const spoken = (passport.code ?? '').replace(/-/g, ' ').split('').join(' ');
    return (
        <section className="bg-card rounded-xl border-2 border-teal-600 p-4 text-center" aria-labelledby="passport-h">
            <h2 id="passport-h" className="flex items-center justify-center gap-1.5 text-base font-semibold">
                <QrCode className="size-5" aria-hidden /> {t('Your Imaging Passport')}
            </h2>
            <p className="text-muted-foreground mt-1 text-sm">{t('Show this at the front desk. It contains no personal or medical information.')}</p>
            {passport.status === 'active' && passport.qrSvg ? (
                <>
                    {/* QR codes are never inverted or filtered by themes: always dark on white. */}
                    <div
                        className="mx-auto mt-3 w-56 rounded-lg bg-white p-2"
                        role="img"
                        aria-label={t('Imaging Passport QR code. The same passport is available as the code below.')}
                        dangerouslySetInnerHTML={{ __html: passport.qrSvg }}
                    />
                    <p className="text-muted-foreground mt-2 text-xs">{t('Or tell the staff this code:')}</p>
                    <p className="font-mono text-2xl font-bold tracking-wider" aria-label={t('Passport code: :code', { code: spoken })}>
                        {passport.code}
                    </p>
                    <p className="text-muted-foreground text-xs">{t('Expires :date', { date: formatDateTime(passport.expiresAt) })}</p>
                    <div className="mt-3 flex flex-wrap justify-center gap-2">
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => {
                                void navigator.clipboard?.writeText(passport.code ?? '').then(() => setCopied(true));
                            }}
                        >
                            <Copy className="size-4" aria-hidden /> <span aria-live="polite">{copied ? t('Copied') : t('Copy code')}</span>
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => router.delete(route('patient.passport.revoke', caseId), { preserveScroll: true })}
                        >
                            {t('Revoke')}
                        </Button>
                    </div>
                </>
            ) : (
                <div className="mt-3">
                    <p className="text-sm">
                        {passport.status === 'redeemed'
                            ? t('Your passport was scanned by the staff. Thank you!')
                            : t('No active passport on this device (expired, revoked or shown on another device).')}
                    </p>
                    <Button
                        className="mt-2"
                        size="sm"
                        onClick={() => router.post(route('patient.passport.issue', caseId), {}, { preserveScroll: true })}
                    >
                        <RefreshCw className="size-4" aria-hidden /> {t('Issue a new passport')}
                    </Button>
                </div>
            )}
        </section>
    );
}

/** Always-visible urgent button: works without the chat, the AI or any message limit. */
function UrgentButton({ caseId, active, raisedAt }: { caseId: number; active: boolean; raisedAt: string | null }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const raise = () => {
        if (!window.confirm(t('Send an urgent alert to your care team now? If you are in danger, call your local emergency number first.'))) return;
        setBusy(true);
        router.post(route('patient.urgent', caseId), {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    return (
        <div className="bg-background/95 sticky top-0 z-30 -mx-1 rounded-lg border-2 border-red-700 p-2 shadow-sm backdrop-blur dark:border-red-400">
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                <button
                    type="button"
                    onClick={raise}
                    disabled={busy}
                    className="inline-flex min-h-11 w-full shrink-0 items-center justify-center gap-1.5 rounded-md bg-red-700 px-3 py-2 text-sm font-bold text-white hover:bg-red-800 focus-visible:ring-2 focus-visible:ring-red-500 focus-visible:ring-offset-2 focus-visible:outline-none disabled:opacity-60 sm:w-auto"
                >
                    <Siren className="size-5" aria-hidden /> {busy ? t('Sending…') : t('I have symptoms now')}
                </button>
                <p className="min-w-0 text-xs sm:flex-1">
                    {active
                        ? raisedAt
                            ? t('Urgent alert active since :time: your care team has been notified.', { time: formatDateTime(raisedAt) })
                            : t('Urgent alert active: your care team has been notified.')
                        : t('Trouble breathing, chest pain, swelling or feeling faint? Press to alert your care team.')}{' '}
                    {/* Short on phones so the sticky bar never hides the page; the full notice is in the banner and below. */}
                    <span className="sm:hidden">{t('In an emergency, call your local emergency number.')}</span>
                    <span className="hidden sm:inline">
                        {t(
                            'This app does not replace emergency services: in an emergency call your local emergency number (for example 911 in the US, 192 in Brazil).',
                        )}
                    </span>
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

/**
 * After the scan: exam done → report → approved guidance → received → read confirmation → next steps.
 * Patients only ever see released reports and clinician-approved, communicated messages.
 */
function AfterYourScan({ data }: { data: NonNullable<Props['aftersign']> }) {
    const t = useT();
    const [busy, setBusy] = useState<number | null>(null);
    const received = data.nextSteps.length > 0;
    const allRead = received && data.nextSteps.every((n) => n.acknowledgedAt);
    const pendingFollowUp = data.nextSteps.some((n) => !n.resolved);
    const checklist: { label: string; done: boolean }[] = [
        { label: t('Exam completed'), done: true },
        { label: t('Report available to you'), done: data.reportStatus === 'available' },
        { label: t('Guidance approved by a clinician and sent to you'), done: received },
        { label: t('You confirmed you read it'), done: allRead },
        { label: t('Follow-up completed'), done: received && !pendingFollowUp },
    ];

    return (
        <section aria-labelledby="after-h" className="bg-card space-y-3 rounded-xl border p-4">
            <h2 id="after-h" className="text-base font-semibold">
                {t('After your scan')}
            </h2>
            <ul className="grid gap-1 text-sm sm:grid-cols-2" aria-label={t('Progress after your scan')}>
                {checklist.map((s) => (
                    <li key={s.label} className="flex items-center gap-1.5">
                        {s.done ? (
                            <CheckCircle2 className="size-4 text-teal-700 dark:text-teal-300" aria-hidden />
                        ) : (
                            <Circle className="text-muted-foreground size-4" aria-hidden />
                        )}
                        <span>
                            {s.label}
                            <span className="sr-only">: {s.done ? t('done') : t('not yet')}</span>
                        </span>
                    </li>
                ))}
            </ul>
            <p className="text-sm">{t(reportStatusText[data.reportStatus])}</p>
            {received ? (
                <div className="space-y-2">
                    <p className="text-sm font-semibold">{t('Next steps from your care team')}</p>
                    {data.nextSteps.map((n) => (
                        <div key={n.id} className="rounded-lg border border-teal-300 bg-teal-50 p-3 text-sm dark:bg-teal-950">
                            <p className="text-xs font-semibold">
                                {n.kindLabel} · {t('approved by a clinician')}
                                {n.communicatedAt ? ` · ${t('sent :date', { date: formatDateTime(n.communicatedAt) })}` : ''}
                            </p>
                            {/* The approved message is shown exactly as the clinician approved it (not machine-translated). */}
                            <p className="mt-1">{n.message}</p>
                            {n.dueDate && <p className="mt-1 text-xs">{t('Suggested by: :date', { date: formatDate(n.dueDate) })}</p>}
                            <p className="mt-1 text-xs">
                                {n.resolved ? t('Follow-up completed.') : t('Follow-up pending: your care team will track it with you.')}
                            </p>
                            {n.amended && (
                                <p className="mt-1 text-xs font-semibold">
                                    {t('Your report was updated after this message. Your care team will contact you if anything changes.')}
                                </p>
                            )}
                            {n.acknowledgedAt ? (
                                <p className="mt-2 text-xs text-teal-900 dark:text-teal-100">
                                    <Check className="inline size-3" aria-hidden />{' '}
                                    {t('You confirmed you read this on :date.', { date: formatDateTime(n.acknowledgedAt) })}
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
                                    {t('I have read this')}
                                </Button>
                            )}
                        </div>
                    ))}
                </div>
            ) : (
                <p className="text-muted-foreground text-sm">
                    {t('No follow-up messages yet. Your care team will contact you if anything is needed.')}
                </p>
            )}
            {data.report && (
                <details className="text-sm">
                    <summary className="cursor-pointer font-medium">
                        {t('Read your report (version :version)', { version: data.report.version })}
                    </summary>
                    <pre className="bg-muted/40 mt-2 rounded-md border p-2 text-xs whitespace-pre-wrap">{data.report.body}</pre>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {t(
                            'Reports use medical language and are shown as signed, in their original language. Your doctor will explain what it means for you.',
                        )}
                    </p>
                </details>
            )}
        </section>
    );
}
