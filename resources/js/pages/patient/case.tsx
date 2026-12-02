import { CareTimeline, type CareTimelineData } from '@/components/rc/journey';
import { SafeMarkdown } from '@/components/rc/marie';
import { MarieFloating } from '@/components/rc/marie-floating';
import { MyQuestions, WhereToGo, type Facility, type MyQuestion } from '@/components/rc/patient-extras';
import { Questionnaire, type PatientQuestion } from '@/components/rc/questionnaire';
import { formatDate, formatDateTime, formatValue } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import PatientLayout from '@/layouts/patient-layout';
import { useT } from '@/lib/i18n';
import { type ChatMessage } from '@/types/case';
import { Head, router, usePage, usePoll } from '@inertiajs/react';
import {
    BookOpen,
    CalendarClock,
    Check,
    CheckCircle2,
    ChevronRight,
    Circle,
    Copy,
    ExternalLink,
    HelpCircle,
    QrCode,
    RefreshCw,
    Siren,
    Sparkles,
} from 'lucide-react';
import { useState } from 'react';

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
        modality: string;
        patientName: string;
        firstName: string;
    };
    canEdit: boolean;
    myQuestions: MyQuestion[];
    facility: Facility;
    questions: PatientQuestion[];
    drafts: { id: number; key: string; label: string; value: string }[];
    care: CareTimelineData;
    urgent: boolean;
    urgentAlert: { raisedAt: string | null; source: string; stage?: string } | null;
    postExamTask: { status: string; createdAt: string; resolvedAt: string | null } | null;
    learnMore: { id: string; title: string; publisher: string; url: string; language: string; status: string }[];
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

/** One obvious next step for the patient, from the recorded state only (nothing is invented). */
function nextForPatient(p: Props, t: ReturnType<typeof useT>): { title: string; detail: string } {
    const s = p.case.state;
    if (p.canEdit) return { title: t('Answer your pre-screening questions'), detail: t('It takes a few minutes. "I don\'t know" is a fine answer.') };
    if (s === 'COMPLETE' || s === 'ACQUISITION_COMPLETE') {
        return { title: t('Your exam is done'), detail: t('Your results and any next steps will appear below when your care team shares them.') };
    }
    if (s === 'CANCELED') return { title: t('This exam was canceled'), detail: t('Your care team will contact you if anything else is needed.') };
    return {
        title: t('Bring your Imaging Passport'),
        detail: t('Your answers are with your care team. Show the passport code at the front desk; tell the staff about any change.'),
    };
}

export default function PatientCase() {
    const t = useT();
    const p = usePage<Props>().props;
    const c = p.case;
    const [saving, setSaving] = useState<string | null>(null);
    usePoll(10000, { only: ['case', 'care', 'passport', 'urgent', 'urgentAlert', 'aftersign', 'postExamTask', 'myQuestions'] });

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
    const submit = () => router.post(route('cases.action', [c.id, 'submit_intake']), { version: c.version }, { preserveScroll: true });

    const suggestions = p.canEdit
        ? [
              c.modality === 'MR' ? t('What happens during an MRI?') : t('What happens during a CT scan with contrast?'),
              t('Why do you ask these questions?'),
              t("I'm not sure about one of the answers."),
          ]
        : [t('How should I prepare for my exam?'), t('What should I bring?'), t('Who can I talk to about my results?')];
    const next = nextForPatient(p, t);
    const done = ['ACQUISITION_COMPLETE', 'COMPLETE'].includes(c.state);

    return (
        <PatientLayout>
            <Head title={t('My exam')} />

            <section className="bg-card rounded-xl border p-4" aria-labelledby="hello-h">
                <h1 id="hello-h" className="text-xl font-semibold">
                    {t('Hello, :name', { name: c.firstName })}
                </h1>
                <p className="mt-2 text-base font-medium">{c.examName}</p>
                <p className="text-muted-foreground mt-1 flex flex-wrap items-center gap-1.5 text-sm">
                    <CalendarClock className="size-4" aria-hidden />
                    {c.scheduledAt ? formatDateTime(c.scheduledAt) : t('Your imaging center will confirm the date and time.')} · {c.institution}
                </p>
                <UrgentAction
                    caseId={c.id}
                    active={p.urgent}
                    raisedAt={p.urgentAlert?.raisedAt ?? null}
                    seen={!!p.urgentAlert?.stage && p.urgentAlert.stage !== 'registered'}
                    postExam={p.postExamTask}
                    institution={c.institution}
                />
            </section>

            <section className="border-brand-teal rounded-xl border-2 p-4" aria-labelledby="next-h">
                <p className="text-muted-foreground text-xs font-medium">{t('Next for you')}</p>
                <h2 id="next-h" className="mt-0.5 flex items-center gap-1.5 text-lg font-semibold">
                    <ChevronRight className="size-5" aria-hidden /> {next.title}
                </h2>
                <p className="mt-1 text-sm">{next.detail}</p>
                <details className="mt-3">
                    <summary className="text-brand-teal cursor-pointer text-sm font-medium dark:text-teal-300">
                        {t('See every step of your journey')}
                    </summary>
                    <div className="mt-2">
                        <CareTimeline data={p.care} title={t('Your imaging journey')} />
                    </div>
                </details>
            </section>

            {p.canEdit && p.drafts.length > 0 && (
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

            {p.canEdit ? (
                <Questionnaire caseId={c.id} questions={p.questions} saving={saving} onSave={save} onSubmit={submit} />
            ) : (
                <>
                    {p.passport && !done && <PassportCard caseId={c.id} passport={p.passport} />}
                    <details className="bg-card rounded-xl border p-4">
                        <summary className="cursor-pointer text-base font-semibold">{t('Your answers')}</summary>
                        <p className="text-muted-foreground mt-2 text-sm">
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
                    </details>
                </>
            )}

            {p.aftersign && done && <AfterYourScan data={p.aftersign} />}

            {c.state !== 'CANCELED' && <WhereToGo caseId={c.id} facility={p.facility} scheduled={!!c.scheduledAt} />}
            <AboutYourExam p={p} />
            <MyQuestions caseId={c.id} questions={p.myQuestions} />

            <MarieFloating
                caseId={c.id}
                context="patient"
                channel="patient"
                audience="patient"
                messages={p.messages}
                onDone={reload}
                renderAnswer={(m) => <PatientAnswer m={m} />}
                suggestions={suggestions}
                placeholder={p.canEdit ? t('Type your answer or a question…') : t('Ask a question about your exam…')}
                emptyText={
                    p.canEdit
                        ? t(
                              "Hi, I'm Marie. I can explain the questions or note your answers for you to confirm. I can't clear you for the exam; your care team reviews everything.",
                          )
                        : t("Hi, I'm Marie. I can explain what to expect. For anything about your own care, your care team is the right contact.")
                }
            />
        </PatientLayout>
    );
}

/**
 * Plain-language information with progressive disclosure. No unreviewed instructions are presented as validated:
 * specific preparation must be confirmed by the imaging center; public sources live under "Learn more" with their
 * original language and editorial status.
 */
function AboutYourExam({ p }: { p: Props }) {
    const t = useT();
    const c = p.case;
    const isMr = c.modality === 'MR';
    const approved = (p.aftersign?.nextSteps ?? []).filter((n) => n.communicatedAt);
    const item = 'bg-card rounded-xl border p-4';
    const summary = 'cursor-pointer text-base font-semibold';
    return (
        <section aria-labelledby="info-h" className="space-y-2">
            <h2 id="info-h" className="flex items-center gap-1.5 text-base font-semibold">
                <BookOpen className="size-5" aria-hidden /> {t('Information about your exam')}
            </h2>
            <details className={item}>
                <summary className={summary}>{t('About your exam')}</summary>
                <p className="mt-2 text-sm">
                    {isMr
                        ? t('An MRI uses a strong magnet and radio waves to make detailed pictures. It does not use X-rays.')
                        : t(
                              'A CT scan uses X-rays and a computer to make detailed pictures. Contrast is a liquid given through a vein that makes some parts show up more clearly.',
                          )}
                </p>
                <p className="text-muted-foreground mt-1 text-xs">{t('General information, not personal instructions.')}</p>
            </details>
            <details className={item}>
                <summary className={summary}>{t('How to prepare')}</summary>
                <p className="mt-2 text-sm">
                    {t(
                        'Specific preparation instructions (food, drink, medicines) have not been reviewed for this demo. Please confirm them with :institution.',
                        { institution: c.institution },
                    )}
                </p>
                <p className="text-muted-foreground mt-1 text-xs">{t('Status: DRAFT — not clinically reviewed.')}</p>
            </details>
            <details className={item}>
                <summary className={summary}>{t('What to expect')}</summary>
                <p className="mt-2 text-sm">
                    {isMr
                        ? t(
                              'The team checks for metal, implants and devices before you enter the scanner room, and you may be asked to change clothes. The scanner is noisy; you will be offered hearing protection.',
                          )
                        : t('A nurse or technologist checks your answers with you before the scan. Tell them about any change since you answered.')}
                </p>
                <p className="text-muted-foreground mt-1 text-xs">{t('General information, not personal instructions.')}</p>
            </details>
            <details className={item}>
                <summary className={summary}>{t('Guidance from your care team')}</summary>
                {approved.length ? (
                    <ul className="mt-2 space-y-1 text-sm">
                        {approved.map((n) => (
                            <li key={n.id}>{n.message}</li>
                        ))}
                    </ul>
                ) : (
                    <p className="mt-2 text-sm">{t('No messages from your care team yet. Approved messages will appear here.')}</p>
                )}
            </details>
            <details className={item}>
                <summary className={summary}>{t('Frequently asked questions')}</summary>
                <dl className="mt-2 space-y-3 text-sm">
                    <div>
                        <dt className="font-medium">{t('What if I do not know an answer?')}</dt>
                        <dd className="text-muted-foreground">
                            {t('Choose "I don\'t know". It is never treated as "no": the team checks it with you.')}
                        </dd>
                    </div>
                    <div>
                        <dt className="font-medium">{t('Who sees my answers?')}</dt>
                        <dd className="text-muted-foreground">
                            {t('Your care team at :institution. This demo uses synthetic data only.', { institution: c.institution })}
                        </dd>
                    </div>
                    <div>
                        <dt className="font-medium">{t('Is Marie a doctor?')}</dt>
                        <dd className="text-muted-foreground">
                            {t('No. Marie is software that helps you through the journey. She cannot clear you for an exam; your care team decides.')}
                        </dd>
                    </div>
                    <div>
                        <dt className="font-medium">{t('When should I press "I have symptoms now"?')}</dt>
                        <dd className="text-muted-foreground">
                            {t(
                                'If you feel unwell now, for example trouble breathing, chest pain, swelling of the face or throat, or feeling faint. It records an alert for your care team. In an emergency, call your local emergency number.',
                            )}
                        </dd>
                    </div>
                </dl>
            </details>
            {p.learnMore.length > 0 && (
                <details className={item}>
                    <summary className={summary}>{t('Learn more')}</summary>
                    <p className="text-muted-foreground mt-2 text-xs">
                        {t(
                            'Public patient-education websites. They are general information, written in English, and not reviewed for you personally.',
                        )}
                    </p>
                    <ul className="mt-2 space-y-2 text-sm">
                        {p.learnMore.map((s) => (
                            <li key={s.id}>
                                <a
                                    href={s.url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="text-brand-teal inline-flex items-start gap-1 underline dark:text-teal-300"
                                >
                                    <ExternalLink className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                                    <span lang="en">{s.title}</span>
                                </a>
                                <span className="text-muted-foreground block text-xs">
                                    {s.publisher} · {t('in English')} ·{' '}
                                    {s.status === 'REVIEWED' ? t('reviewed') : t('DRAFT — not clinically reviewed')}
                                    <span className="sr-only"> {t('(opens in a new tab)')}</span>
                                </span>
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            <p className="text-muted-foreground flex items-center gap-1 pt-1 text-xs">
                <HelpCircle className="size-3.5" aria-hidden /> {t('Always follow the instructions your imaging center gives you.')}
            </p>
        </section>
    );
}

/**
 * "I have symptoms now": compact, always in the page flow (never hidden behind sticky bars), independent of Marie
 * and of any AI budget. One press records the alert; the confirmation appears only after the server recorded it.
 * It never promises immediate care or continuous monitoring, and never assumes a country from language or preset.
 */
function UrgentAction({
    caseId,
    active,
    raisedAt,
    seen,
    postExam,
    institution,
}: {
    caseId: number;
    active: boolean;
    raisedAt: string | null;
    seen?: boolean;
    postExam: Props['postExamTask'];
    institution: string;
}) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    const raise = () => {
        setBusy(true);
        setFailed(false);
        router.post(route('patient.urgent', caseId), {}, { preserveScroll: true, onError: () => setFailed(true), onFinish: () => setBusy(false) });
    };
    const openTask = postExam?.status === 'OPEN';
    return (
        <div className="mt-3 border-t pt-3" id="urgent-action">
            <button
                type="button"
                onClick={raise}
                disabled={busy}
                aria-describedby="urgent-help"
                className="inline-flex min-h-11 scroll-mt-24 items-center gap-1.5 rounded-md border-2 border-red-700 px-3 py-2 text-sm font-semibold text-red-800 hover:bg-red-50 focus-visible:ring-2 focus-visible:ring-red-600 focus-visible:ring-offset-2 focus-visible:outline-none disabled:opacity-60 dark:border-red-400 dark:text-red-200 dark:hover:bg-red-950"
            >
                <Siren className="size-4" aria-hidden /> {busy ? t('Sending…') : t('I have symptoms now')}
            </button>
            <p id="urgent-help" className="text-muted-foreground mt-1 text-xs">
                {t('Feeling unwell right now? Press to alert your care team. In an emergency, call your local emergency number.')}
            </p>
            {(active || openTask) && (
                <p
                    role="status"
                    className="mt-2 rounded-md border border-red-300 bg-red-50 p-2 text-sm text-red-950 dark:bg-red-950 dark:text-red-100"
                >
                    {active
                        ? t('Alert recorded:time. Your care team at :institution can see it.', {
                              time: raisedAt ? ` (${formatDateTime(raisedAt)})` : '',
                              institution,
                          })
                        : t('Recorded as a task for your care team at :institution, who will review it.', { institution })}{' '}
                    {active && seen && <strong>{t('A member of your care team has seen your alert.')} </strong>}
                    {t('This app is not monitored continuously and does not replace emergency services.')}
                </p>
            )}
            {failed && (
                <p role="alert" className="mt-2 text-sm font-semibold text-red-800 dark:text-red-200">
                    {t('The alert could not be sent. Tell the staff directly or call your local emergency number.')}
                </p>
            )}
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
