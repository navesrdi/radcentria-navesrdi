import { DraftBadge } from '@/components/rc/status';
import { type EvidenceCard as Card } from '@/types/case';
import { ExternalLink } from 'lucide-react';

export function EvidenceCardView({ card, section, compact = false }: { card: Card; section?: string; compact?: boolean }) {
    return (
        <article className="rounded-lg border bg-white p-3 text-sm dark:bg-neutral-900">
            <div className="flex flex-wrap items-center gap-1.5">
                {card.status !== 'REVIEWED' && <DraftBadge>{card.status} — pending clinician review</DraftBadge>}
                {card.urlStatus !== 'ok' && <span className="text-xs font-medium text-red-700">Source link unavailable</span>}
            </div>
            <h4 className="mt-1.5 leading-snug font-semibold">{card.title}</h4>
            <p className="text-muted-foreground text-xs">
                {card.organization} · {card.versionLabel}
            </p>
            <p className="text-muted-foreground mt-1 text-xs">
                <span className="text-foreground font-medium">Section:</span> {section || card.section}
            </p>
            {!compact && <p className="mt-2">{card.summary}</p>}
            {!compact && (
                <p className="text-muted-foreground mt-2 text-xs">
                    <span className="font-medium">Limitations:</span> {card.limitations}
                </p>
            )}
            <a
                href={card.url}
                target="_blank"
                rel="noopener noreferrer"
                className="text-brand-teal mt-2 inline-flex items-center gap-1 text-xs font-medium hover:underline"
            >
                Open source <ExternalLink className="size-3" aria-hidden />
                <span className="sr-only">(opens in a new tab)</span>
            </a>
            <p className="text-muted-foreground mt-1 text-[11px]">Accessed {card.accessedOn} · id: {card.id}</p>
        </article>
    );
}
