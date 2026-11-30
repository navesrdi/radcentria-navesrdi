import { type TraceStep } from '@/types/case';
import { AlertCircle, Bot, CheckCircle2, ShieldCheck, Wrench } from 'lucide-react';

const icon = { model: Bot, tool: Wrench, guard: ShieldCheck, final: CheckCircle2, error: AlertCircle };

/** Visible agent work: each model call and tool step, as it happens. */
export function AgentTrace({ steps, running }: { steps: TraceStep[]; running?: boolean }) {
    if (!steps.length && !running) return null;
    return (
        <ol className="space-y-1 rounded-md border border-dashed bg-neutral-50 p-2 text-xs dark:bg-neutral-800/50" aria-label="Assistant steps" aria-live="polite">
            {steps.map((s) => {
                const Icon = icon[s.type] ?? Bot;
                return (
                    <li key={s.seq} className="flex items-start gap-1.5">
                        <Icon className={`mt-0.5 size-3.5 shrink-0 ${s.type === 'error' ? 'text-red-600' : s.type === 'guard' ? 'text-amber-600' : 'text-teal-700'}`} aria-hidden />
                        <span>
                            <span className="font-medium">{s.label}</span>
                            {s.detail && <span className="text-muted-foreground"> — {s.detail}</span>}
                        </span>
                    </li>
                );
            })}
            {running && (
                <li className="text-muted-foreground flex items-center gap-1.5">
                    <span className="size-2 animate-pulse rounded-full bg-teal-600" aria-hidden /> Working…
                </li>
            )}
        </ol>
    );
}

export function ModeBadge({ mode }: { mode?: string | null }) {
    if (mode === 'offline') {
        return (
            <span className="inline-flex items-center rounded border border-amber-400 bg-amber-50 px-1.5 py-0.5 text-[11px] font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                Offline demo mode — scripted, not live AI
            </span>
        );
    }
    if (mode === 'live') {
        return (
            <span className="inline-flex items-center rounded border border-teal-300 bg-teal-50 px-1.5 py-0.5 text-[11px] font-semibold text-teal-900 dark:bg-teal-950 dark:text-teal-200">
                Live AI (Claude) · tool-grounded
            </span>
        );
    }
    return null;
}
