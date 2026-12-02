import { Textarea } from '@/components/rc/fields';
import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { router } from '@inertiajs/react';
import { CalendarPlus, CheckCircle2, ExternalLink, MapPin, MessageCircleQuestion } from 'lucide-react';
import { useState } from 'react';

export interface MyQuestion {
    id: number;
    audience: 'nurse' | 'technologist' | 'radiologist';
    body: string;
    status: 'open' | 'answered' | 'clarified';
    answer: string | null;
    answeredBy: string | null;
    answeredRole: string | null;
    answeredAt: string | null;
    createdAt: string | null;
}

export interface Facility {
    unit: string;
    entrance: string;
    reception: string;
    waiting: string;
    screening: string;
    accessibility: string;
    documents: string;
    arrive_minutes_before: number;
    companion: string;
    contact: string;
    address: string | null;
    synthetic: boolean;
    mapUrl: string | null;
}

const AUDIENCE: Record<string, string> = { nurse: 'Nursing team', technologist: 'Technologist', radiologist: 'Radiologist' };
const STATUS: Record<string, string> = { open: 'Waiting for an answer', answered: 'Answered', clarified: 'Clarified' };

/**
 * "My Questions": the patient leaves a question for a specific member of the care team. A professional's answer is
 * shown with who answered (never mixed with Marie's educational replies). Not a channel for urgent symptoms.
 */
export function MyQuestions({ caseId, questions, bare = false }: { caseId: number; questions: MyQuestion[]; bare?: boolean }) {
    const t = useT();
    const [audience, setAudience] = useState('nurse');
    const [body, setBody] = useState('');
    const [busy, setBusy] = useState(false);
    const send = () => {
        setBusy(true);
        router.post(
            route('patient.questions.store', caseId),
            { audience, body },
            { preserveScroll: true, onSuccess: () => setBody(''), onFinish: () => setBusy(false) },
        );
    };
    return (
        <section aria-labelledby="myq-h" className={bare ? '' : 'bg-card rounded-xl border p-4'}>
            <h2 id="myq-h" className={bare ? 'sr-only' : 'flex items-center gap-1.5 text-base font-semibold'}>
                <MessageCircleQuestion className="size-5" aria-hidden /> {t('My questions for the care team')}
            </h2>
            <p className="text-muted-foreground mt-1 text-sm">
                {t(
                    'Write down anything you want to ask. Your care team sees it on your case. If you feel unwell right now, use "Need help now?" at the top.',
                )}
            </p>
            <div className="mt-3 space-y-2">
                <label htmlFor="myq-to" className="text-sm font-medium">
                    {t('Who should answer?')}
                </label>
                <select
                    id="myq-to"
                    className="border-input bg-background h-11 w-full rounded-md border px-2 text-base"
                    value={audience}
                    onChange={(e) => setAudience(e.target.value)}
                >
                    {Object.entries(AUDIENCE).map(([k, v]) => (
                        <option key={k} value={k}>
                            {t(v)}
                        </option>
                    ))}
                </select>
                <p className="text-muted-foreground text-xs">
                    {t('Your care team at the imaging center can read it; the role you choose is asked to answer.')}
                </p>
                <label htmlFor="myq-body" className="text-sm font-medium">
                    {t('Your question')}
                </label>
                <Textarea id="myq-body" rows={2} maxLength={1000} value={body} onChange={(e) => setBody(e.target.value)} />
                <Button onClick={send} disabled={busy || !body.trim()} className="min-h-11">
                    {t('Save my question')}
                </Button>
            </div>
            {questions.length > 0 && (
                <ul className="mt-4 space-y-3">
                    {questions.map((q) => (
                        <li key={q.id} className="rounded-lg border p-3 text-sm">
                            <p className="text-muted-foreground text-xs">
                                {t('To')}: {t(AUDIENCE[q.audience])} · {formatDateTime(q.createdAt)} ·{' '}
                                <span className="font-semibold">{t(STATUS[q.status])}</span>
                            </p>
                            <p className="mt-1 whitespace-pre-line">{q.body}</p>
                            {q.answer && (
                                <div className="mt-2 rounded-md bg-teal-50 p-2 dark:bg-teal-950">
                                    <p className="text-xs font-semibold">
                                        {t('Answer from :name (:role)', { name: q.answeredBy ?? '', role: q.answeredRole ?? '' })} ·{' '}
                                        {formatDateTime(q.answeredAt)}
                                    </p>
                                    <p className="mt-0.5 whitespace-pre-line">{q.answer}</p>
                                </div>
                            )}
                            {q.status === 'answered' && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    className="mt-2"
                                    onClick={() => router.post(route('patient.questions.clarified', [caseId, q.id]), {}, { preserveScroll: true })}
                                >
                                    <CheckCircle2 className="size-4" aria-hidden /> {t('This answers my question')}
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/** Where to go and what to bring, from the institution's configuration (synthetic in this demo). */
export function WhereToGo({ caseId, facility, scheduled, bare = false }: { caseId: number; facility: Facility; scheduled: boolean; bare?: boolean }) {
    const t = useT();
    const steps = [facility.entrance, facility.reception, facility.screening, facility.waiting];
    return (
        <section aria-labelledby="where-h" className={bare ? '' : 'bg-card rounded-xl border p-4'}>
            <h2 id="where-h" className={bare ? 'sr-only' : 'flex items-center gap-1.5 text-base font-semibold'}>
                <MapPin className="size-5" aria-hidden /> {t('On the day: where to go')}
            </h2>
            <p className="mt-1 text-sm font-medium">{facility.unit}</p>
            {facility.synthetic && (
                <p className="text-muted-foreground text-xs">{t('Synthetic facility for this demo: not a real building or address.')}</p>
            )}
            <ol className="mt-2 ml-5 list-decimal space-y-0.5 text-sm">
                {steps.map((s, i) => (
                    <li key={i}>{s}</li>
                ))}
            </ol>
            <dl className="mt-3 grid gap-1 text-sm sm:grid-cols-[auto_1fr] sm:gap-x-3">
                <dt className="font-medium">{t('Arrive')}</dt>
                <dd>{t(':min minutes before your appointment', { min: facility.arrive_minutes_before })}</dd>
                <dt className="font-medium">{t('Bring')}</dt>
                <dd>{facility.documents}</dd>
                <dt className="font-medium">{t('Companion')}</dt>
                <dd>{facility.companion}</dd>
                <dt className="font-medium">{t('Accessibility')}</dt>
                <dd>{facility.accessibility}</dd>
                <dt className="font-medium">{t('Questions on the day')}</dt>
                <dd>{facility.contact}</dd>
            </dl>
            <div className="mt-3 flex flex-wrap gap-2">
                {scheduled && (
                    <a
                        href={route('patient.calendar', caseId)}
                        className="hover:bg-accent inline-flex min-h-11 items-center gap-1.5 rounded-md border px-3 text-sm font-medium"
                    >
                        <CalendarPlus className="size-4" aria-hidden /> {t('Add to my calendar (.ics)')}
                    </a>
                )}
                {facility.mapUrl && (
                    <a
                        href={facility.mapUrl}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="hover:bg-accent inline-flex min-h-11 items-center gap-1.5 rounded-md border px-3 text-sm font-medium"
                    >
                        <ExternalLink className="size-4" aria-hidden /> {t('Open the address in a map')}
                    </a>
                )}
            </div>
            {scheduled && (
                <p className="text-muted-foreground mt-1 text-xs">
                    {t('The calendar file has no medical details; it includes a reminder one day before.')}
                </p>
            )}
        </section>
    );
}

/** Staff side of "My Questions": answer in the platform (recorded with the professional's name). */
export function PatientQuestionsPanel({ caseId, questions, role }: { caseId: number; questions: MyQuestion[]; role: string }) {
    const t = useT();
    const [answers, setAnswers] = useState<Record<number, string>>({});
    if (questions.length === 0) return null;
    return (
        <section aria-labelledby="pq-h" className="bg-card rounded-xl border">
            <h2 id="pq-h" className="border-b px-4 py-2.5 text-sm font-semibold">
                {t("Patient's questions")} · {t(':n open', { n: questions.filter((q) => q.status === 'open').length })}
            </h2>
            <ul className="space-y-3 p-4">
                {questions.map((q) => (
                    <li key={q.id} className="rounded-md border p-2 text-sm">
                        <p className="text-muted-foreground text-xs">
                            {t('To')}: {t(AUDIENCE[q.audience])} · {formatDateTime(q.createdAt)} · {t(STATUS[q.status])}
                        </p>
                        <p className="mt-0.5 whitespace-pre-line">{q.body}</p>
                        {q.answer ? (
                            <p className="mt-1 text-xs">
                                <span className="font-semibold">{t('Answered by :name', { name: q.answeredBy ?? '' })}:</span> {q.answer}
                            </p>
                        ) : ['nurse', 'technologist', 'radiologist'].includes(role) ? (
                            <div className="mt-2 space-y-1">
                                <label htmlFor={`pq-${q.id}`} className="text-xs font-medium">
                                    {t('Your answer (the patient sees it with your name)')}
                                </label>
                                <Textarea
                                    id={`pq-${q.id}`}
                                    rows={2}
                                    value={answers[q.id] ?? ''}
                                    onChange={(e) => setAnswers({ ...answers, [q.id]: e.target.value })}
                                />
                                <Button
                                    size="sm"
                                    disabled={!(answers[q.id] ?? '').trim()}
                                    onClick={() =>
                                        router.post(route('questions.answer', [caseId, q.id]), { answer: answers[q.id] }, { preserveScroll: true })
                                    }
                                >
                                    {t('Send answer')}
                                </Button>
                            </div>
                        ) : null}
                    </li>
                ))}
            </ul>
        </section>
    );
}
