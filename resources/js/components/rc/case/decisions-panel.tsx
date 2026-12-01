import { Panel } from '@/components/rc/fields';
import { ProvenanceChip, ScreeningPill, StatusPill, formatDateTime, formatValue } from '@/components/rc/status';
import { type Decision, type EscalationItem, type EvidenceCard, type Fact } from '@/types/case';
import { AlertTriangle, ArrowRight, Stethoscope } from 'lucide-react';

import { t } from '@/lib/i18n';
export function EscalationsAndDecisions({
    escalations,
    decisions,
    evidence,
}: {
    escalations: EscalationItem[];
    decisions: Decision[];
    evidence: EvidenceCard[];
}) {
    if (!escalations.length && !decisions.length) return null;
    const byId = Object.fromEntries(evidence.map((e) => [e.id, e]));

    return (
        <Panel title={t('Escalations & radiologist decisions')} id="esc-h">
            <ol className="space-y-3">
                {escalations.map((e) => (
                    <li key={`e${e.id}`} className="rounded-lg border border-red-200 p-3 dark:border-red-900">
                        <div className="flex flex-wrap items-center gap-2">
                            <AlertTriangle className="size-4 text-red-700" aria-hidden />
                            <span className="text-sm font-semibold">{t('Escalation by :name', { name: e.createdBy })}</span>
                            <StatusPill tone={e.status === 'OPEN' ? 'review' : e.status === 'ANSWERED' ? 'done' : 'pending'}>
                                {t(
                                    (
                                        {
                                            OPEN: 'Open item',
                                            ANSWERED: 'Answered',
                                            INFO_REQUESTED: 'Information requested',
                                            CANCELED: 'Canceled',
                                        } as Record<string, string>
                                    )[e.status] ?? e.status,
                                )}
                            </StatusPill>
                            <span className="text-muted-foreground text-xs">
                                {t('v')}
                                {e.caseVersion} · {formatDateTime(e.createdAt)}
                            </span>
                            {e.agentRunId && <span className="text-xs text-teal-700">{t('assistant-drafted, human-sent')}</span>}
                        </div>
                        <p className="mt-1.5 text-sm">
                            <span className="font-medium">{t('Reason:')}</span> {e.reason}
                        </p>
                        {e.question && e.question !== e.reason && (
                            <p className="mt-1 text-sm whitespace-pre-line">
                                <span className="font-medium">{t('Question:')}</span> {e.question}
                            </p>
                        )}
                        {e.snapshot?.screening && (
                            <p className="mt-1.5 text-xs">
                                {t('Snapshot screening:')} <ScreeningPill status={e.snapshot.screening.status} />
                            </p>
                        )}
                    </li>
                ))}
                {decisions.map((d) => (
                    <li
                        key={`d${d.id}`}
                        className={`rounded-lg border p-3 ${d.isStale ? 'border-amber-400 bg-amber-50/60 dark:bg-amber-950/30' : 'border-teal-200 dark:border-teal-900'}`}
                    >
                        <div className="flex flex-wrap items-center gap-2">
                            <Stethoscope className="size-4 text-teal-700" aria-hidden />
                            <span className="text-sm font-semibold">{d.decisionLabel}</span>
                            <span className="text-muted-foreground text-xs">
                                {d.reviewer} · v{d.caseVersion} · {formatDateTime(d.createdAt)}
                            </span>
                            {d.isStale && (
                                <StatusPill tone="review">
                                    {t('Stale')} — {d.staleReason}
                                </StatusPill>
                            )}
                        </div>
                        {d.protocol && (
                            <p className="mt-1 text-sm">
                                {t('Protocol:')} <strong>{d.protocol.code}</strong> — {d.protocol.name}
                            </p>
                        )}
                        <p className="mt-1 text-sm">
                            <span className="font-medium">{t('Rationale:')}</span> {d.rationale}
                        </p>
                        {d.evidenceIds.length > 0 && (
                            <p className="mt-1 text-xs">
                                {t('Sources reviewed by the radiologist:')}{' '}
                                {d.evidenceIds.map((id) => (
                                    <a
                                        key={id}
                                        href={byId[id]?.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="text-brand-teal mr-2 hover:underline"
                                    >
                                        {byId[id]?.title ?? id}
                                    </a>
                                ))}
                            </p>
                        )}
                    </li>
                ))}
            </ol>
        </Panel>
    );
}

/** A change is material when the value, the collection date or the entry unit changed (provenance-only = confirmed). */
const isMaterial = (c: Fact) => (c.changes ?? (c.changed ? ['value'] : [])).some((k) => k !== 'provenance');

export function ChangesSinceIntake({ changes, sinceVersion = null }: { changes: Fact[]; sinceVersion?: number | null }) {
    const material = changes.filter(isMaterial);
    const confirmed = changes.filter((c) => !isMaterial(c));
    return (
        <Panel
            title={t('What changed since intake')}
            id="diff-h"
            actions={<span className="text-muted-foreground text-xs">{t('Staff and imported updates')}</span>}
        >
            {changes.length === 0 ? (
                <p className="text-muted-foreground text-sm">{t('No changes since the patient submitted.')}</p>
            ) : (
                <>
                    {material.length === 0 && <p className="text-muted-foreground text-sm">{t('No values, dates or units changed.')}</p>}
                    <ul className="divide-y text-sm">
                        {material.map((c) => {
                            const isNew = (c.changes ?? []).includes('new') || c.previousValue === null || c.previousValue === undefined;
                            return (
                                <li key={c.id} className="py-1.5">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="font-medium">{c.label}:</span>
                                        {!isNew && (
                                            <>
                                                <span className="text-muted-foreground line-through">{formatValue(c.previousValue ?? null)}</span>
                                                <ArrowRight className="size-3" aria-hidden />
                                            </>
                                        )}
                                        <span className="font-semibold">{formatValue(c.value, c.unit)}</span>
                                        <ProvenanceChip source={c.source} />
                                        {isNew && <span className="text-xs font-medium text-sky-700">{t('new')}</span>}
                                        {sinceVersion !== null && c.caseVersion > sinceVersion && (
                                            <span className="rounded bg-red-100 px-1 text-[11px] font-bold text-red-900 dark:bg-red-900 dark:text-red-50">
                                                {t('after the last decision')}
                                            </span>
                                        )}
                                        {(c.changes ?? [])
                                            .filter((k) => k !== 'new')
                                            .map((k) => (
                                                <span
                                                    key={k}
                                                    className="rounded bg-amber-100 px-1 text-[11px] font-medium text-amber-900 dark:bg-amber-900 dark:text-amber-50"
                                                >
                                                    {t(':what changed', { what: t(k) })}
                                                </span>
                                            ))}
                                        <span className="text-muted-foreground text-xs">— {c.author?.name ?? c.sourceDetail}</span>
                                    </div>
                                    {(c.observedOn || c.previousObservedOn || (c.enteredUnit && c.enteredUnit !== c.unit) || c.previousEntered) && (
                                        <p className="text-muted-foreground mt-0.5 text-xs">
                                            {c.observedOn && `Collected ${formatDateTime(c.observedOn).split(',')[0]}`}
                                            {c.previousObservedOn &&
                                                c.previousObservedOn !== c.observedOn &&
                                                ` (was ${formatDateTime(c.previousObservedOn).split(',')[0]})`}
                                            {c.enteredUnit && c.enteredUnit !== c.unit && ` · entered as ${c.enteredValue} ${c.enteredUnit}`}
                                            {c.previousEntered && ` (was entered as ${c.previousEntered})`}
                                            {c.previousSource && ` · previously ${c.previousSource}`}
                                        </p>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                    {confirmed.length > 0 && (
                        <p className="text-muted-foreground mt-2 text-xs">
                            {t('Confirmed unchanged:')} {confirmed.map((c) => c.label).join(', ')}.
                        </p>
                    )}
                </>
            )}
        </Panel>
    );
}
