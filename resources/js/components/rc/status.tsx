import { intlLocale, t, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { type Tone } from '@/types/case';
import { AlertTriangle, CheckCircle2, Circle, Clock, Info, OctagonAlert, Siren } from 'lucide-react';

const toneClass: Record<Tone, string> = {
    info: 'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950 dark:text-sky-200 dark:ring-sky-800',
    pending: 'bg-amber-50 text-amber-900 ring-amber-200 dark:bg-amber-950 dark:text-amber-200 dark:ring-amber-800',
    review: 'bg-red-50 text-red-800 ring-red-200 dark:bg-red-950 dark:text-red-200 dark:ring-red-800',
    done: 'bg-teal-50 text-teal-800 ring-teal-200 dark:bg-teal-950 dark:text-teal-200 dark:ring-teal-800',
    neutral: 'bg-neutral-100 text-neutral-700 ring-neutral-200 dark:bg-neutral-800 dark:text-neutral-300 dark:ring-neutral-700',
};

const toneIcon: Record<Tone, typeof Info> = {
    info: Info,
    pending: Clock,
    review: AlertTriangle,
    done: CheckCircle2,
    neutral: Circle,
};

/** Status pill: color is never the only indicator (icon + text). */
export function StatusPill({ tone, children, className }: { tone: Tone; children: React.ReactNode; className?: string }) {
    const Icon = toneIcon[tone];
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset',
                toneClass[tone],
                className,
            )}
        >
            <Icon className="size-3.5 shrink-0" aria-hidden="true" />
            {children}
        </span>
    );
}

export function screeningTone(status: string | null | undefined): Tone {
    switch (status) {
        case 'SCREENING_COMPLETE':
            return 'done';
        case 'INFORMATION_REQUIRED':
            return 'pending';
        case 'CLINICIAN_REVIEW_REQUIRED':
        case 'URGENT_HANDOFF':
            return 'review';
        case 'OUT_OF_SCOPE':
            return 'neutral';
        default:
            return 'neutral';
    }
}

export const screeningShort: Record<string, string> = {
    SCREENING_COMPLETE: 'No flags',
    INFORMATION_REQUIRED: 'Information required',
    CLINICIAN_REVIEW_REQUIRED: 'Clinician review required',
    OUT_OF_SCOPE: 'Out of scope',
    URGENT_HANDOFF: 'Urgent handoff',
};

export function ScreeningPill({ status }: { status: string | null | undefined }) {
    const t = useT();
    if (!status) return <span className="text-muted-foreground text-xs">{t('Not evaluated')}</span>;
    return <StatusPill tone={screeningTone(status)}>{t(screeningShort[status] ?? status)}</StatusPill>;
}

const sourceStyle: Record<string, string> = {
    patient_reported: 'bg-violet-50 text-violet-800 ring-violet-200 dark:bg-violet-950 dark:text-violet-200 dark:ring-violet-800',
    staff_confirmed: 'bg-teal-50 text-teal-800 ring-teal-200 dark:bg-teal-950 dark:text-teal-200 dark:ring-teal-800',
    imported: 'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950 dark:text-sky-200 dark:ring-sky-800',
    calculated: 'bg-neutral-100 text-neutral-700 ring-neutral-200 dark:bg-neutral-800 dark:text-neutral-300 dark:ring-neutral-700',
};

const sourceLabel: Record<string, string> = {
    patient_reported: 'Patient-reported',
    staff_confirmed: 'Staff-confirmed',
    imported: 'Imported',
    calculated: 'Calculated',
};

export function ProvenanceChip({ source, label }: { source: string; label?: string }) {
    return (
        <span
            className={cn(
                'inline-flex items-center rounded px-1.5 py-0.5 text-[11px] font-medium ring-1 ring-inset',
                sourceStyle[source] ?? sourceStyle.calculated,
            )}
        >
            {label ?? t(sourceLabel[source] ?? source)}
        </span>
    );
}

export function DraftBadge({ children }: { children?: React.ReactNode }) {
    const t = useT();
    return (
        <span className="inline-flex items-center gap-1 rounded border border-dashed border-amber-400 bg-amber-50 px-1.5 py-0.5 text-[11px] font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200">
            <OctagonAlert className="size-3" aria-hidden="true" />
            {children ?? t('DRAFT — pending clinical approval')}
        </span>
    );
}

export function UrgentBanner() {
    const t = useT();
    return (
        <div
            role="alert"
            className="flex items-start gap-3 rounded-lg border-2 border-red-600 bg-red-50 p-4 text-red-900 dark:bg-red-950 dark:text-red-100"
        >
            <Siren className="mt-0.5 size-6 shrink-0" aria-hidden="true" />
            <div>
                <p className="text-base font-bold">{t('Tell the staff now, or seek emergency care.')}</p>
                <p className="text-sm">
                    {t(
                        'If you have trouble breathing, chest pain, throat or face swelling, or feel faint, call your local emergency number or go to the nearest emergency department. Do not wait for a reply here.',
                    )}
                </p>
            </div>
        </div>
    );
}

export function formatValue(value: string | null, unit?: string | null): string {
    if (value === null || value === undefined) return t('Not answered');
    const map: Record<string, string> = {
        yes: 'Yes',
        no: 'No',
        unknown: 'Unknown',
        mild: 'Mild',
        moderate: 'Moderate',
        severe: 'Severe',
        female: 'Female',
        male: 'Male',
    };
    // Values (numbers, units, free text) are shown exactly as recorded; only fixed answer words are translated.
    return (map[value] ? t(map[value]) : value) + (unit ? ` ${unit}` : '');
}

/** Dates and times in the visitor's locale (en-US, pt-BR, es-419). The stored value is unchanged. */
export function formatDateTime(iso: string | null | undefined): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString(intlLocale(), { dateStyle: 'medium', timeStyle: 'short' });
}

export function formatDate(iso: string | null | undefined): string {
    if (!iso) return '—';
    return new Date(iso + (iso.length === 10 ? 'T00:00:00' : '')).toLocaleDateString(intlLocale(), { dateStyle: 'medium' });
}

/** Numbers in the visitor's locale, with the precision given (never rounds more than requested). */
export function formatNumber(n: number | string | null | undefined, maxFractionDigits = 2): string {
    if (n === null || n === undefined || n === '') return '—';
    const v = typeof n === 'number' ? n : Number(n);
    return Number.isFinite(v) ? v.toLocaleString(intlLocale(), { maximumFractionDigits: maxFractionDigits }) : String(n);
}
