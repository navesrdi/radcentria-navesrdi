import { DraftBadge } from '@/components/rc/status';
import { type EvidenceCard as Card } from '@/types/case';
import { ExternalLink } from 'lucide-react';

import { t } from '@/lib/i18n';
export function EvidenceCardView({ card, section, compact = false }: { card: Card; section?: string; compact?: boolean }) {
    return (
        <article className="bg-card rounded-lg border p-3 text-sm">
            <div className="flex flex-wrap items-center gap-1.5">
                {card.status !== 'REVIEWED' && <DraftBadge>{t('DRAFT — pending clinician review')}</DraftBadge>}
                <span className="text-muted-foreground text-[11px]">{t('Original language: English')}</span>
                {card.urlStatus !== 'ok' && <span className="text-xs font-medium text-red-700">{t('Source link unavailable')}</span>}
            </div>
            <h4 lang="en" className="mt-1.5 leading-snug font-semibold">
                {card.title}
            </h4>
            <p lang="en" className="text-muted-foreground text-xs">
                {card.organization} · {card.versionLabel}
            </p>
            <p className="text-muted-foreground mt-1 text-xs">
                <span className="text-foreground font-medium">{t('Section:')}</span> {section || card.section}
            </p>
            {!compact && (
                <p lang="en" className="mt-2">
                    {card.summary}
                </p>
            )}
            {!compact && (
                <p lang="en" className="text-muted-foreground mt-2 text-xs">
                    <span className="font-medium">{t('Limitations:')}</span> {card.limitations}
                </p>
            )}
            <a
                href={card.url}
                target="_blank"
                rel="noopener noreferrer"
                className="text-brand-teal mt-2 inline-flex items-center gap-1 text-xs font-medium hover:underline"
            >
                {t('Open source')} <ExternalLink className="size-3" aria-hidden />
                <span className="sr-only">{t('(opens in a new tab)')}</span>
            </a>
            <p className="text-muted-foreground mt-1 text-[11px]">
                {t('Accessed :date', { date: card.accessedOn ?? '—' })} · id: {card.id}
            </p>
        </article>
    );
}
