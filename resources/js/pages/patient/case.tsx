import { CareTimeline, type CareTimelineData } from '@/components/rc/journey';
import { SafeMarkdown } from '@/components/rc/marie';
import { MarieFloating } from '@/components/rc/marie-floating';
import { MyQuestions, WhereToGo, type Facility, type MyQuestion } from '@/components/rc/patient-extras';
import { HelpButton } from '@/components/rc/patient-help';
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
    MapPin,
    MessageCircleQuestion,
    QrCode,
    RefreshCw,
    Route,
    Sparkles,
} from 'lucide-react';
import { useEffect, useState } from 'react';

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

/** One primary action for the patient, from the recorded state only (nothing is invented). */
function primaryFor(p: Props, t: ReturnType<typeof useT>): { title: string; detail: string; action: string | null; target: string | null } {
    const s = p.case.state;
    const answered = p.questions.filter((q) => q.required && q.value !== null).length;
    const required = p.questions.filter((q) => q.required).length;
    if (p.canEdit) {
        return answered > 0
            ? {
                  title: t('Finish your pre-screening'),
                  detail: t(':answered of :required answered. "I don\'t know" is a fine answer.', { answered, required }),
                  action: t('Continue pre-screening'),
                  target: 'questionnaire',
              }
            : {
                  title: t('Answer a few questions before your exam'),
                  detail: t('It takes a few minutes. "I don\'t know" is a fine answer.'),
                  action: t('Start pre-screening'),
                  target: 'questionnaire',
              };
    }
    if (s === 'CANCELED')
        return {
            title: t('This exam was canceled'),
            detail: t('Your care team will contact you if anything else is needed.'),
            action: null,
            target: null,
        };
    if (s === 'COMPLETE' || s === 'ACQUISITION_COMPLETE') {
        const unread = (p.aftersign?.nextSteps ?? []).some((n) => !n.acknowledgedAt);
        return unread
            ? {
                  title: t('Your care team sent you a message'),
                  detail: t('Please read it and confirm you saw it.'),
                  action: t('Read the message'),
                  target: 'results',
              }
            : {
                  title: t('Your exam is done'),
                  detail: t('Your results and any next steps appear here when your care team shares them.'),
                  action: t('See results and next steps'),
                  target: 'results',
              };
    }
    // The passport shares the patient's answers; it is never a clinical clearance. The message follows the official state.
    if (p.urgent) {
        return {
            title: t('Your urgent alert is with your care team'),
            detail: t('Follow the staff instructions. Your exam continues only after they have assessed you.'),
            action: p.passport?.status === 'active' ? t('Show my Imaging Passport') : null,
            target: p.passport?.status === 'active' ? 'passport' : null,
        };
    }
    return p.passport?.status === 'active'
        ? {
              title: t('Pre-screening submitted'),
              detail: t('Show your Imaging Passport at the front desk: it shares your answers. Your care team still reviews them before the exam.'),
              action: t('Show my Imaging Passport'),
              target: 'passport',
          }
        : {
              title: t('Your answers are with your care team'),
              detail: t('They review them before your exam. Tell the staff about any change.'),
              action: null,
              target: null,
          };
}

export default function PatientCase() {
    const t = useT();
    const p = usePage<Props>().props;
    const c = p.case;
    const [saving, setSaving] = useState<string | null>(null);
    const [open, setOpen] = useState<Record<string, boolean>>({});
    // Questionnaire focus mode: opened ONLY by the patient's explicit action (kept across a reload in this tab).
    const focusKey = `rc-q-open-${c.id}`;
    const [focus, setFocusState] = useState(false);
    useEffect(() => setFocusState(sessionStorage.getItem(focusKey) === '1'), [focusKey]);
    const setFocus = (v: boolean) => {
        sessionStorage.setItem(focusKey, v ? '1' : '0');
        setFocusState(v);
        window.scrollTo({ top: 0 });
    };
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
    const submit = () =>
        router.post(
            route('cases.action', [c.id, 'submit_intake']),
            { version: c.version },
            { preserveScroll: true, onSuccess: () => setFocus(false) },
        );

    const suggestions = p.canEdit
        ? [
              c.modality === 'MR' ? t('What happens during an MRI?') : t('What happens during a CT scan with contrast?'),
              t('Why do you ask these questions?'),
              t("I'm not sure about one of the answers."),
          ]
        : [t('How should I prepare for my exam?'), t('What should I bring?'), t('Who can I talk to about my results?')];
    const primary = primaryFor(p, t);
    const done = ['ACQUISITION_COMPLETE', 'COMPLETE'].includes(c.state);
    // Never opens by itself (e.g. after confirming a Marie proposal): only from "Start / Continue pre-screening".
    const showQuestionnaire = p.canEdit && focus;
    const reveal = (target: string | null) => {
        if (!target) return;
        if (target === 'questionnaire') {
            setFocus(true);
            return;
        }
        setOpen((o) => ({ ...o, [target]: true }));
        requestAnimationFrame(() => document.getElementById(`sec-${target}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    };
    const help = {
        active: p.urgent,
        raisedAt: p.urgentAlert?.raisedAt ?? null,
        seen: !!p.urgentAlert?.stage && p.urgentAlert.stage !== 'registered',
        postExamOpen: p.postExamTask?.status === 'OPEN',
    };

    const marie = (
        <MarieFloating
            caseId={c.id}
            context="patient"
            channel="patient"
            audience="patient"
            messages={p.messages}
            onDone={reload}
            renderAnswer={(m) => <PatientAnswer m={m} />}
            extraTop={p.canEdit && p.drafts.length > 0 ? <DraftsConfirm drafts={p.drafts} saving={saving} onConfirm={confirmDraft} /> : undefined}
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
    );
    const headerAction = <HelpButton caseId={c.id} institution={c.institution} contact={p.facility?.contact ?? null} status={help} />;

    // Focus mode: only the guided questionnaire (answers are saved as they are given; "Save and close" returns home).
    if (showQuestionnaire) {
        return (
            <PatientLayout headerAction={headerAction}>
                <Head title={t('Pre-screening')} />
                <div className="flex items-center justify-between gap-2">
                    <div className="min-w-0">
                        <p className="text-muted-foreground text-xs">{c.examName}</p>
                        <h1 className="text-lg font-semibold">{t('Pre-screening')}</h1>
                    </div>
                    <Button variant="outline" size="sm" onClick={() => setFocus(false)}>
                        {t('Save and close')}
                    </Button>
                </div>
                {p.drafts.length > 0 && (
                    <div className="rc-drafts-page">
                        <DraftsConfirm drafts={p.drafts} saving={saving} onConfirm={confirmDraft} />
                    </div>
                )}
                <Questionnaire caseId={c.id} questions={p.questions} saving={saving} onSave={save} onSubmit={submit} />
                <p className="text-muted-foreground text-center text-xs">
                    {t('Your answers are saved as you go. You can close and continue later.')}
                </p>
                {marie}
            </PatientLayout>
        );
    }

    return (
        <PatientLayout headerAction={headerAction}>
            <Head title={t('My exam')} />

            <section className="bg-card rounded-2xl border p-5 shadow-sm" aria-labelledby="hello-h">
                <p className="text-muted-foreground text-sm">{t('Hello, :name', { name: c.firstName })}</p>
                <h1 id="hello-h" className="mt-1 text-2xl leading-tight font-semibold tracking-tight">
                    {c.examName}
                </h1>
                <p className="text-muted-foreground mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                    <CalendarClock className="size-4" aria-hidden />
                    <span>{c.scheduledAt ? formatDateTime(c.scheduledAt) : t('Your imaging center will confirm the date and time.')}</span>
                    <span aria-hidden>·</span>
                    <span>{c.institution}</span>
                </p>
                <JourneyLine care={p.care} fallback={c.stateLabel} onOpen={() => reveal('journey')} />
                {(help.active || help.postExamOpen) && (
                    <p role="status" className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-950 dark:bg-red-950 dark:text-red-100">
                        {help.active
                            ? help.seen
                                ? t('Your urgent alert was seen by your care team.')
                                : t('Your urgent alert was sent to your care team.')
                            : t('Your report was recorded as a task for your care team.')}
                    </p>
                )}

                <div className="mt-5 border-t pt-4">
                    <h2 className="text-base font-semibold">{primary.title}</h2>
                    <p className="text-muted-foreground mt-0.5 text-sm">{primary.detail}</p>
                    {primary.action && (
                        <Button className="mt-3 min-h-11 w-full sm:w-auto" onClick={() => reveal(primary.target)}>
                            {primary.action} <ChevronRight className="size-4" aria-hidden />
                        </Button>
                    )}
                </div>
            </section>

            {p.canEdit && p.drafts.length > 0 && (
                <div className="rc-drafts-page">
                    <DraftsConfirm drafts={p.drafts} saving={saving} onConfirm={confirmDraft} />
                </div>
            )}

            {p.passport && !done && !p.canEdit && (
                <div id="sec-passport" className="scroll-mt-20">
                    <PassportCard caseId={c.id} passport={p.passport} />
                </div>
            )}

            {p.aftersign && done && (
                <div id="sec-results" className="scroll-mt-20">
                    <AfterYourScan data={p.aftersign} />
                </div>
            )}

            <section aria-labelledby="journey-h" className="bg-card rounded-2xl border">
                <Row
                    id="journey"
                    title={t('My journey')}
                    icon={<Route className="size-5" aria-hidden />}
                    open={open.journey}
                    onToggle={(v) => setOpen((o) => ({ ...o, journey: v }))}
                    headingId="journey-h"
                >
                    <CareTimeline data={p.care} title={t('Your imaging journey')} />
                </Row>
                {!p.canEdit && (
                    <Row
                        id="answers"
                        title={t('My answers')}
                        icon={<Check className="size-5" aria-hidden />}
                        open={open.answers}
                        onToggle={(v) => setOpen((o) => ({ ...o, answers: v }))}
                    >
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
                    </Row>
                )}
                <Row
                    id="prepare"
                    title={t('Preparation and what to expect')}
                    icon={<BookOpen className="size-5" aria-hidden />}
                    open={open.prepare}
                    onToggle={(v) => setOpen((o) => ({ ...o, prepare: v }))}
                >
                    <AboutYourExam p={p} />
                </Row>
                {c.state !== 'CANCELED' && (
                    <Row
                        id="where"
                        title={t('Getting there and calendar')}
                        icon={<MapPin className="size-5" aria-hidden />}
                        open={open.where}
                        onToggle={(v) => setOpen((o) => ({ ...o, where: v }))}
                    >
                        <WhereToGo caseId={c.id} facility={p.facility} scheduled={!!c.scheduledAt} bare />
                    </Row>
                )}
                <Row
                    id="questions"
                    title={p.myQuestions.length ? t('My questions (:n)', { n: p.myQuestions.length }) : t('My questions for the care team')}
                    icon={<MessageCircleQuestion className="size-5" aria-hidden />}
                    open={open.questions}
                    onToggle={(v) => setOpen((o) => ({ ...o, questions: v }))}
                >
                    <MyQuestions caseId={c.id} questions={p.myQuestions} bare />
                </Row>
            </section>

            {marie}
        </PatientLayout>
    );
}

/** What Marie noted, waiting for the patient's confirmation (shown on the page and inside Marie's panel). */
function DraftsConfirm({
    drafts,
    saving,
    onConfirm,
}: {
    drafts: Props['drafts'];
    saving: string | null;
    onConfirm: (id: number, accept: boolean) => void;
}) {
    const t = useT();
    return (
        <section
            className="mb-3 rounded-2xl border border-teal-300 bg-teal-50 p-4 dark:bg-teal-950"
            aria-label={t('Please confirm what Marie understood')}
        >
            <h2 className="flex items-center gap-1.5 text-sm font-semibold">
                <Sparkles className="size-4" aria-hidden /> {t('Please confirm what Marie understood')}
            </h2>
            <p className="mt-1 text-xs">{t('Nothing counts until you confirm it.')}</p>
            <ul className="mt-2 space-y-2">
                {drafts.map((d) => (
                    <li key={d.id} className="bg-card flex flex-wrap items-center justify-between gap-2 rounded-lg p-2 text-sm">
                        <span>
                            <span className="font-medium">{d.label}:</span> {formatValue(d.value)}
                        </span>
                        <span className="flex gap-1.5">
                            <Button size="sm" disabled={saving !== null} onClick={() => onConfirm(d.id, true)}>
                                {t("That's right")}
                            </Button>
                            <Button size="sm" variant="outline" disabled={saving !== null} onClick={() => onConfirm(d.id, false)}>
                                {t('Not right')}
                            </Button>
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** My journey at a glance: the current stage and progress, one tap for every step. */
function JourneyLine({ care, fallback, onOpen }: { care: CareTimelineData; fallback: string; onOpen: () => void }) {
    const t = useT();
    const stages = care.stages.filter((s) => s.status !== 'not_applicable');
    const idx = stages.findIndex((s) => s.status === 'current' || s.status === 'blocked');
    const done = stages.filter((s) => s.status === 'done').length;
    const current = idx >= 0 ? stages[idx] : null;
    return (
        <button type="button" onClick={onOpen} className="mt-4 block w-full text-left">
            <div className="flex items-center justify-between gap-2 text-sm">
                <span className="font-medium">{current ? current.label : fallback}</span>
                <span className="text-muted-foreground text-xs">
                    {t('Step :n of :total', { n: Math.min(done + 1, stages.length), total: stages.length })}
                </span>
            </div>
            <div className="mt-1.5 flex gap-1" aria-hidden>
                {stages.map((s) => (
                    <span
                        key={s.key}
                        className={`h-1.5 flex-1 rounded-full ${s.status === 'done' ? 'bg-brand-teal' : s.status === 'current' ? 'bg-teal-300' : s.status === 'blocked' ? 'bg-amber-400' : 'bg-muted'}`}
                    />
                ))}
            </div>
        </button>
    );
}

/** One expandable row of the patient's secondary information (progressive disclosure, one card, no stacked boxes). */
function Row({
    id,
    title,
    icon,
    open,
    onToggle,
    headingId,
    children,
}: {
    id: string;
    title: string;
    icon: React.ReactNode;
    open?: boolean;
    onToggle: (v: boolean) => void;
    headingId?: string;
    children: React.ReactNode;
}) {
    return (
        <details
            id={`sec-${id}`}
            className="group scroll-mt-20 border-b last:border-b-0"
            open={open}
            onToggle={(e) => onToggle((e.target as HTMLDetailsElement).open)}
        >
            <summary className="flex min-h-12 cursor-pointer list-none items-center gap-3 px-4 py-3 font-medium [&::-webkit-details-marker]:hidden">
                <span className="text-brand-teal dark:text-teal-300">{icon}</span>
                <span id={headingId} className="flex-1">
                    {title}
                </span>
                <ChevronRight className="text-muted-foreground size-4 transition-transform group-open:rotate-90" aria-hidden />
            </summary>
            <div className="px-4 pb-4">{children}</div>
        </details>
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
    const item = 'border-b py-2 last:border-b-0';
    const summary = 'cursor-pointer text-sm font-medium';
    return (
        <section aria-label={t('Information about your exam')} className="divide-y-0">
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
                        <dt className="font-medium">{t('When should I use "Need help now?"?')}</dt>
                        <dd className="text-muted-foreground">
                            {t(
                                'It is at the top of the page. Choose "I feel unwell right now" if you have trouble breathing, chest pain, swelling of the face or throat, or feel faint: you can send an urgent alert to your care team. In an emergency, call your local emergency number.',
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
