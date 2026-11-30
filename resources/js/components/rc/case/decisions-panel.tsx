import { Panel } from '@/components/rc/fields';
import { ProvenanceChip, ScreeningPill, StatusPill, formatDateTime, formatValue } from '@/components/rc/status';
import { type Decision, type EscalationItem, type EvidenceCard, type Fact } from '@/types/case';
import { AlertTriangle, ArrowRight, Stethoscope } from 'lucide-react';

export function EscalationsAndDecisions({ escalations, decisions, evidence }: { escalations: EscalationItem[]; decisions: Decision[]; evidence: EvidenceCard[] }) {
    if (!escalations.length && !decisions.length) return null;
    const byId = Object.fromEntries(evidence.map((e) => [e.id, e]));

    return (
        <Panel title="Escalations & radiologist decisions" id="esc-h">
            <ol className="space-y-3">
                {escalations.map((e) => (
                    <li key={`e${e.id}`} className="rounded-lg border border-red-200 p-3 dark:border-red-900">
                        <div className="flex flex-wrap items-center gap-2">
                            <AlertTriangle className="size-4 text-red-700" aria-hidden />
                            <span className="text-sm font-semibold">Escalation by {e.createdBy}</span>
                            <StatusPill tone={e.status === 'OPEN' ? 'review' : e.status === 'ANSWERED' ? 'done' : 'pending'}>{e.status.replace('_', ' ').toLowerCase()}</StatusPill>
                            <span className="text-muted-foreground text-xs">
                                v{e.caseVersion} · {formatDateTime(e.createdAt)}
                            </span>
                            {e.agentRunId && <span className="text-xs text-teal-700">assistant-drafted, human-sent</span>}
                        </div>
                        <p className="mt-1.5 text-sm">
                            <span className="font-medium">Reason:</span> {e.reason}
                        </p>
                        {e.question && e.question !== e.reason && (
                            <p className="mt-1 text-sm whitespace-pre-line">
                                <span className="font-medium">Question:</span> {e.question}
                            </p>
                        )}
                        {e.snapshot?.screening && (
                            <p className="mt-1.5 text-xs">
                                Snapshot screening: <ScreeningPill status={e.snapshot.screening.status} />
                            </p>
                        )}
                    </li>
                ))}
                {decisions.map((d) => (
                    <li key={`d${d.id}`} className={`rounded-lg border p-3 ${d.isStale ? 'border-amber-400 bg-amber-50/60 dark:bg-amber-950/30' : 'border-teal-200 dark:border-teal-900'}`}>
                        <div className="flex flex-wrap items-center gap-2">
                            <Stethoscope className="size-4 text-teal-700" aria-hidden />
                            <span className="text-sm font-semibold">{d.decisionLabel}</span>
                            <span className="text-muted-foreground text-xs">
                                {d.reviewer} · v{d.caseVersion} · {formatDateTime(d.createdAt)}
                            </span>
                            {d.isStale && <StatusPill tone="review">Stale — {d.staleReason}</StatusPill>}
                        </div>
                        {d.protocol && (
                            <p className="mt-1 text-sm">
                                Protocol: <strong>{d.protocol.code}</strong> — {d.protocol.name}
                            </p>
                        )}
                        <p className="mt-1 text-sm">
                            <span className="font-medium">Rationale:</span> {d.rationale}
                        </p>
                        {d.evidenceIds.length > 0 && (
                            <p className="mt-1 text-xs">
                                Sources:{' '}
                                {d.evidenceIds.map((id) => (
                                    <a key={id} href={byId[id]?.url} target="_blank" rel="noopener noreferrer" className="text-brand-teal mr-2 hover:underline">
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

export function ChangesSinceIntake({ changes }: { changes: Fact[] }) {
    return (
        <Panel title="What changed since intake" id="diff-h" actions={<span className="text-muted-foreground text-xs">Staff and imported updates</span>}>
            {changes.length === 0 ? (
                <p className="text-muted-foreground text-sm">No changes since the patient submitted.</p>
            ) : (
                <>
                    {changes.filter((c) => c.changed).length === 0 && <p className="text-muted-foreground text-sm">No values changed.</p>}
                    <ul className="divide-y text-sm">
                        {changes
                            .filter((c) => c.changed)
                            .map((c) => (
                                <li key={c.id} className="flex flex-wrap items-center gap-1.5 py-1.5">
                                    <span className="font-medium">{c.label}:</span>
                                    {c.previousValue !== undefined && c.previousValue !== null && (
                                        <>
                                            <span className="text-muted-foreground line-through">{formatValue(c.previousValue)}</span>
                                            <ArrowRight className="size-3" aria-hidden />
                                        </>
                                    )}
                                    <span className="font-semibold">{formatValue(c.value, c.unit)}</span>
                                    <ProvenanceChip source={c.source} />
                                    {c.previousValue === null || c.previousValue === undefined ? <span className="text-xs font-medium text-sky-700">new</span> : null}
                                    <span className="text-muted-foreground text-xs">— {c.author?.name ?? c.sourceDetail}</span>
                                </li>
                            ))}
                    </ul>
                    {changes.filter((c) => !c.changed).length > 0 && (
                        <p className="text-muted-foreground mt-2 text-xs">
                            Confirmed unchanged: {changes.filter((c) => !c.changed).map((c) => c.label).join(', ')}.
                        </p>
                    )}
                </>
            )}
        </Panel>
    );
}
