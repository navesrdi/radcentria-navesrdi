import { Check } from 'lucide-react';

/** Pizza-tracker style journey. Steps depend on the institution's workflow preset. No time estimates. */
export function JourneyTracker({ steps, current, note, canceled }: { steps: string[]; current: number; note: string | null; canceled: boolean }) {
    return (
        <section aria-labelledby="journey-h" className="rounded-xl border bg-white p-4 dark:bg-neutral-900">
            <h2 id="journey-h" className="text-sm font-semibold">
                Your imaging journey
            </h2>
            <ol className="mt-3 flex items-start">
                {steps.map((s, i) => {
                    const done = !canceled && i < current;
                    const active = !canceled && i === current;
                    return (
                        <li key={s} className="relative flex flex-1 flex-col items-center text-center" aria-current={active ? 'step' : undefined}>
                            {i > 0 && <span className={`absolute top-3.5 right-1/2 -z-0 h-1 w-full ${done || active ? 'bg-brand-teal' : 'bg-neutral-200 dark:bg-neutral-700'}`} aria-hidden />}
                            <span
                                className={`relative z-10 flex size-7 items-center justify-center rounded-full border-2 text-xs font-bold ${
                                    done ? 'border-brand-teal bg-brand-teal text-white' : active ? 'border-brand-teal text-brand-teal bg-white dark:bg-neutral-900' : 'border-neutral-300 bg-white text-neutral-400 dark:bg-neutral-900'
                                }`}
                            >
                                {done ? <Check className="size-4" aria-hidden /> : i + 1}
                            </span>
                            <span className={`mt-1.5 px-0.5 text-[11px] leading-tight ${active ? 'font-semibold' : 'text-muted-foreground'}`}>
                                {s}
                                <span className="sr-only">{done ? ' (done)' : active ? ' (current step)' : ' (upcoming)'}</span>
                            </span>
                        </li>
                    );
                })}
            </ol>
            {note && <p className="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">{note}</p>}
        </section>
    );
}
