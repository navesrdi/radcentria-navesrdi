import { Textarea, TriChoice } from '@/components/rc/fields';
import { formatValue } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { ArrowLeft, ArrowRight, CheckCircle2, Pencil } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';

export interface PatientQuestion {
    key: string;
    label: string;
    question: string;
    type: 'tri' | 'text';
    required: boolean;
    value: string | null;
    source: string | null;
    confirmedByStaff: boolean;
    group: string;
    groupLabel: string;
    why: string | null;
}

/** Plain-language "why we ask", per topic (general information; the care team explains anything specific). */
const GROUP_WHY: Record<string, string> = {
    'Allergic-like reactions': 'Knowing about a previous reaction helps the team plan your exam as safely as possible.',
    'Kidney function': 'Contrast leaves the body through the kidneys, so the team checks a few things about your kidneys.',
    Medications: 'Some medicines need a check by the team before an exam with contrast.',
    Pregnancy: 'The team plans imaging differently when someone may be pregnant.',
    'MRI safety': 'The MRI magnet is always on. Implants, devices and metal must be checked by the team before you enter the room.',
    'MRI contrast': 'Knowing about a previous reaction helps the team plan your exam as safely as possible.',
};

/**
 * Step-by-step pre-screening (Sprint 5). Answers are saved to the server as soon as they are given, so opening
 * Marie, switching language or theme, or reloading never loses or changes them; the current step is kept per case
 * in this browser tab. Unanswered questions are reported in an accessible error summary; "I don't know" is always
 * a valid answer and is never treated as "no". A review step lists every answer before submission.
 */
export function Questionnaire({
    caseId,
    questions,
    saving,
    onSave,
    onSubmit,
}: {
    caseId: number;
    questions: PatientQuestion[];
    saving: string | null;
    onSave: (key: string, value: string) => void;
    onSubmit: () => void;
}) {
    const t = useT();
    const groups = useMemo(() => {
        const out: { id: string; label: string; items: PatientQuestion[] }[] = [];
        for (const q of questions) {
            const g = out.find((x) => x.id === q.group);
            if (g) g.items.push(q);
            else out.push({ id: q.group, label: q.groupLabel, items: [q] });
        }
        return out;
    }, [questions]);
    const total = groups.length + 1; // + review
    const storageKey = `rc-step-${caseId}`;
    const [step, setStep] = useState(0);
    const [errors, setErrors] = useState<string[]>([]);
    const heading = useRef<HTMLHeadingElement>(null);
    const errorBox = useRef<HTMLDivElement>(null);

    // Resume where something is still missing — never at a stale later step (e.g. jumping straight to an unrelated
    // question). A step the patient went back to stays where they left it.
    useEffect(() => {
        const firstIncomplete = groups.findIndex((g) => g.items.some((q) => q.required && q.value === null));
        const target = firstIncomplete === -1 ? groups.length : firstIncomplete;
        const s = Number(sessionStorage.getItem(storageKey));
        setStep(Number.isFinite(s) && s >= 0 && s < target ? s : target);
    }, [storageKey]); // eslint-disable-line react-hooks/exhaustive-deps

    const go = (s: number) => {
        setErrors([]);
        setStep(s);
        sessionStorage.setItem(storageKey, String(s));
        requestAnimationFrame(() => heading.current?.focus());
    };

    const missingIn = (items: PatientQuestion[]) => items.filter((q) => q.required && q.value === null);
    const next = () => {
        const missing = missingIn(groups[step].items);
        if (missing.length) {
            setErrors(missing.map((q) => q.key));
            requestAnimationFrame(() => errorBox.current?.focus());
            return;
        }
        go(step + 1);
    };

    const isReview = step === groups.length;
    const allMissing = missingIn(questions);
    const answered = questions.filter((q) => q.required && q.value !== null).length;
    const required = questions.filter((q) => q.required).length;

    return (
        <section className="bg-card rounded-xl border p-4" aria-labelledby="q-step-h">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <p className="text-muted-foreground text-xs font-medium">{t('Step :n of :total', { n: step + 1, total })}</p>
                <p className="text-muted-foreground text-xs">{t(':answered of :required answered', { answered, required })}</p>
            </div>
            <div
                className="bg-muted mt-1.5 h-2 overflow-hidden rounded-full"
                role="progressbar"
                aria-label={t('Questionnaire progress')}
                aria-valuemin={1}
                aria-valuemax={total}
                aria-valuenow={step + 1}
                aria-valuetext={t('Step :n of :total', { n: step + 1, total })}
            >
                <div className="bg-brand-teal h-full motion-safe:transition-all" style={{ width: `${((step + 1) / total) * 100}%` }} />
            </div>

            <h2 id="q-step-h" ref={heading} tabIndex={-1} className="mt-3 text-lg font-semibold focus:outline-none">
                {isReview ? t('Review your answers') : groups[step].label}
            </h2>

            {errors.length > 0 && (
                <div
                    ref={errorBox}
                    tabIndex={-1}
                    role="alert"
                    className="mt-2 rounded-md border-2 border-amber-600 bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-100"
                >
                    <p className="font-semibold">{t('Please answer these questions (choose "I don\'t know" if you are not sure):')}</p>
                    <ul className="mt-1 ml-4 list-disc">
                        {errors.map((k) => (
                            <li key={k}>
                                <a href={`#q-${k}`} className="underline">
                                    {questions.find((q) => q.key === k)?.label}
                                </a>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {!isReview && (
                <>
                    {GROUP_WHY[groups[step].id] && (
                        <details className="mt-2 text-sm">
                            <summary className="text-brand-teal cursor-pointer font-medium dark:text-teal-300">{t('Why we ask')}</summary>
                            <p className="text-muted-foreground mt-1">{t(GROUP_WHY[groups[step].id])}</p>
                        </details>
                    )}
                    <ol className="mt-3 space-y-5">
                        {groups[step].items.map((q) => (
                            <li key={q.key} id={`q-${q.key}`} className="scroll-mt-20">
                                <p className="text-sm font-medium" id={`ql-${q.key}`}>
                                    {q.question}
                                    {!q.required && <span className="text-muted-foreground font-normal"> ({t('optional')})</span>}
                                </p>
                                {q.why && (
                                    <p className="text-muted-foreground mt-0.5 text-xs" id={`qw-${q.key}`}>
                                        {q.why}
                                    </p>
                                )}
                                {errors.includes(q.key) && (
                                    <p className="mt-1 text-xs font-semibold text-amber-800 dark:text-amber-300" id={`qe-${q.key}`}>
                                        {t('This question needs an answer.')}
                                    </p>
                                )}
                                <div className="mt-2">
                                    {q.type === 'tri' ? (
                                        <TriChoice
                                            name={q.label}
                                            labelledBy={`ql-${q.key}`}
                                            describedBy={
                                                [q.why ? `qw-${q.key}` : '', errors.includes(q.key) ? `qe-${q.key}` : ''].filter(Boolean).join(' ') ||
                                                undefined
                                            }
                                            value={q.value}
                                            onChange={(v) => {
                                                setErrors((e) => e.filter((k) => k !== q.key));
                                                onSave(q.key, v);
                                            }}
                                            disabled={saving !== null}
                                        />
                                    ) : (
                                        <TextAnswer q={q} onSave={(v) => onSave(q.key, v)} disabled={saving !== null} />
                                    )}
                                </div>
                            </li>
                        ))}
                    </ol>
                </>
            )}

            {isReview && (
                <>
                    <p className="text-muted-foreground mt-1 text-sm">
                        {t('Check your answers. "I don\'t know" is a fine answer: a nurse will go through them with you.')}
                    </p>
                    <dl className="mt-3 divide-y text-sm">
                        {groups.map((g, gi) =>
                            g.items.map((q) => (
                                <div key={q.key} className="flex flex-wrap items-start justify-between gap-2 py-2">
                                    <dt className="min-w-0 flex-1">{q.label}</dt>
                                    <dd className="flex items-center gap-2 font-medium">
                                        {q.type === 'text'
                                            ? q.value
                                                ? t('Provided')
                                                : '—'
                                            : q.value === null
                                              ? t('Not answered')
                                              : formatValue(q.value)}
                                        <button
                                            type="button"
                                            onClick={() => go(gi)}
                                            className="text-brand-teal inline-flex min-h-8 items-center gap-1 text-xs underline dark:text-teal-300"
                                        >
                                            <Pencil className="size-3" aria-hidden /> {t('Change')}
                                            <span className="sr-only">: {q.label}</span>
                                        </button>
                                    </dd>
                                </div>
                            )),
                        )}
                    </dl>
                    {allMissing.length > 0 && (
                        <p role="status" className="mt-2 text-sm font-medium text-amber-800 dark:text-amber-300">
                            {t(':count questions still need an answer.', { count: allMissing.length })}
                        </p>
                    )}
                </>
            )}

            <div className="mt-5 flex flex-wrap justify-between gap-2">
                <Button variant="outline" className="min-h-11" disabled={step === 0} onClick={() => go(step - 1)}>
                    <ArrowLeft className="size-4" aria-hidden /> {t('Back')}
                </Button>
                {isReview ? (
                    <Button className="min-h-11" disabled={allMissing.length > 0 || saving !== null} onClick={onSubmit}>
                        <CheckCircle2 className="size-5" aria-hidden /> {t('Submit pre-screening')}
                    </Button>
                ) : (
                    <Button className="min-h-11" onClick={next}>
                        {step === groups.length - 1 ? t('Review answers') : t('Next')} <ArrowRight className="size-4" aria-hidden />
                    </Button>
                )}
            </div>
        </section>
    );
}

function TextAnswer({ q, onSave, disabled }: { q: PatientQuestion; onSave: (v: string) => void; disabled: boolean }) {
    const t = useT();
    const [v, setV] = useState(q.value ?? '');
    return (
        <div className="space-y-1.5">
            <Textarea rows={2} value={v} onChange={(e) => setV(e.target.value)} aria-labelledby={`ql-${q.key}`} maxLength={1000} />
            <Button size="sm" variant="outline" disabled={disabled || !v.trim() || v === q.value} onClick={() => onSave(v)}>
                {t('Save answer')}
            </Button>
        </div>
    );
}
