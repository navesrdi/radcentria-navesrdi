import { Panel } from '@/components/rc/fields';
import { DraftBadge, ScreeningPill, screeningTone } from '@/components/rc/status';
import { type EvidenceCard, type Screening } from '@/types/case';

import { t } from '@/lib/i18n';
const outcomeLabel: Record<string, string> = {
    INFORMATION_REQUIRED: 'Information required',
    CLINICIAN_REVIEW_REQUIRED: 'Clinician review',
    OUT_OF_SCOPE: 'Out of scope',
    URGENT_HANDOFF: 'Urgent',
};

export function ScreeningPanel({ screening, evidence }: { screening: Screening; evidence: EvidenceCard[] }) {
    const byId = Object.fromEntries(evidence.map((e) => [e.id, e]));

    return (
        <Panel
            title={t('Deterministic screening')}
            id="screening-h"
            actions={<span className="text-muted-foreground text-xs">{t('Rules run in code, separate from the AI')}</span>}
        >
            <div className="flex flex-wrap items-center gap-2">
                <ScreeningPill status={screening.status} />
                <span className="text-muted-foreground text-xs">
                    {t('Rule set')} {screening.ruleset.id} {screening.ruleset.version}
                </span>
                {screening.ruleset.status !== 'APPROVED' && <DraftBadge>{t('Rule set pending clinical approval')}</DraftBadge>}
            </div>
            {screening.status === 'SCREENING_COMPLETE' && (
                <p className="text-muted-foreground mt-2 text-sm">{t('No flags among the evaluated rules. This is not a permission to inject.')}</p>
            )}
            {screening.findings.length > 0 && (
                <ul className="mt-3 space-y-2">
                    {screening.findings.map((f) => (
                        <li
                            key={f.ruleId}
                            className={`rounded-lg border-l-4 bg-neutral-50 p-2.5 text-sm dark:bg-neutral-800/50 ${
                                screeningTone(f.outcome) === 'review'
                                    ? 'border-red-500'
                                    : screeningTone(f.outcome) === 'pending'
                                      ? 'border-amber-500'
                                      : 'border-neutral-400'
                            }`}
                        >
                            <p className="text-xs font-semibold">
                                {t(outcomeLabel[f.outcome] ?? f.outcome)} · <code className="font-mono text-[11px]">{f.ruleId}</code>
                            </p>
                            <p className="mt-0.5">{f.message}</p>
                            {f.sources.length > 0 && (
                                <p className="mt-1 text-xs">
                                    {f.sources.map((s) => (
                                        <a
                                            key={s.sourceId}
                                            href={byId[s.sourceId]?.url ?? '#'}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="text-brand-teal mr-2 hover:underline"
                                        >
                                            <span lang="en">
                                                {byId[s.sourceId]?.organization.split(' — ')[0] ?? s.sourceId}: {s.section}
                                            </span>
                                        </a>
                                    ))}
                                </p>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}
