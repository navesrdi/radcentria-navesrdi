import { MarieAvatar } from '@/components/rc/marie';
import { StatusPill } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { type Tone } from '@/types/case';
import { Loader2, RefreshCw } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface Candidate {
    id: number;
    code: string;
    name: string;
    contrast: string;
    status: string;
    fit: 'match' | 'needs_modification' | 'inactive';
    selectable: boolean;
    standingEligible: boolean;
}

interface Recommendation {
    status: 'ready_for_review' | 'needs_review' | 'needs_info' | 'no_match';
    origin: 'ai' | 'deterministic';
    recommended: Candidate | null;
    rationale: string;
    factors: string[];
    pending: string[];
    safety: string[];
    alternatives: Candidate[];
    caseVersion: number;
    cached: boolean;
}

/**
 * Marie's protocol recommendation: one suggested protocol from the institution's approved catalog, why, what is still
 * pending and the safety points, re-evaluated when the case version changes (the server caches per version and safety
 * facts, so polling never triggers a new model call). "Use this protocol" only fills the choice in the decision form:
 * the radiologist still picks the decision and submits it. Alternatives stay one click away.
 */
export function ProtocolRecommendation({
    caseId,
    caseVersion,
    canUse,
    technologist,
    onUse,
}: {
    caseId: number;
    caseVersion: number;
    /** Technologists may only use standing-eligible protocols (same rule as the selection list). */
    canUse: boolean;
    technologist?: boolean;
    onUse: (protocolId: number) => void;
}) {
    const t = useT();
    const [data, setData] = useState<Recommendation | null>(null);
    const [error, setError] = useState(false);
    const [loading, setLoading] = useState(false);
    const [showAlt, setShowAlt] = useState(false);
    const reqId = useRef(0);

    const load = () => {
        const mine = ++reqId.current;
        setLoading(true);
        setError(false);
        fetch(route('cases.protocol-recommendation', caseId), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then((r) => (r.ok ? r.json() : Promise.reject(r.status)))
            .then((d: Recommendation) => mine === reqId.current && setData(d))
            .catch(() => mine === reqId.current && setError(true))
            .finally(() => mine === reqId.current && setLoading(false));
    };
    // Re-evaluated only when the case version changes (a new fact, order change or decision bumps it).
    useEffect(load, [caseId, caseVersion]);

    const tone: Record<Recommendation['status'], Tone> = {
        ready_for_review: 'done',
        needs_review: 'pending',
        needs_info: 'pending',
        no_match: 'review',
    };
    const statusLabel: Record<Recommendation['status'], string> = {
        ready_for_review: t('Ready for your review'),
        needs_review: t('Review the open points first'),
        needs_info: t('Information needed'),
        no_match: t('No approved protocol fits'),
    };
    const contrast = (c: string) =>
        c === 'none' ? t('no contrast') : c === 'iv_gadolinium' ? t('IV gadolinium-based contrast') : t('IV iodinated contrast');
    const outdated = data && data.caseVersion !== caseVersion;

    return (
        <section aria-labelledby="protorec-h" className="bg-card rounded-xl border border-teal-200 dark:border-teal-900">
            <div className="flex items-center justify-between gap-2 border-b px-4 py-2.5">
                <h2 id="protorec-h" className="flex items-center gap-2 text-sm font-semibold">
                    <MarieAvatar size={22} /> {t("Marie's protocol recommendation")}
                </h2>
                <div className="flex items-center gap-2">
                    {data && <StatusPill tone={tone[data.status]}>{statusLabel[data.status]}</StatusPill>}
                    <button
                        type="button"
                        onClick={load}
                        disabled={loading}
                        className="text-muted-foreground hover:text-foreground rounded p-1"
                        aria-label={t('Re-evaluate')}
                        title={t('Re-evaluate')}
                    >
                        {loading ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <RefreshCw className="size-4" aria-hidden />}
                    </button>
                </div>
            </div>
            <div className="space-y-3 px-4 py-3 text-sm" aria-live="polite" aria-busy={loading}>
                {!data && loading && (
                    <p className="text-muted-foreground flex items-center gap-2">
                        <Loader2 className="size-4 animate-spin" aria-hidden />{' '}
                        {t('Marie is reading the order, the indication and the safety facts…')}
                    </p>
                )}
                {error && !data && (
                    <p className="text-muted-foreground">
                        {t('The recommendation is unavailable right now. Choose from the full protocol list below.')}
                    </p>
                )}
                {data && (
                    <>
                        {data.recommended ? (
                            <div>
                                <p className="text-muted-foreground text-xs">{t('Recommended protocol')}</p>
                                <p className="text-base font-semibold">
                                    {data.recommended.name}{' '}
                                    <span className="text-muted-foreground text-xs font-normal">
                                        {data.recommended.code} · {contrast(data.recommended.contrast)}
                                    </span>
                                </p>
                            </div>
                        ) : (
                            <p className="font-medium">{t('No protocol recommended')}</p>
                        )}
                        {data.rationale && <p>{data.rationale}</p>}
                        {data.factors.length > 0 && (
                            <ul className="text-muted-foreground list-disc space-y-0.5 pl-5 text-xs">
                                {data.factors.map((f) => (
                                    <li key={f}>{f}</li>
                                ))}
                            </ul>
                        )}
                        {data.pending.length > 0 && (
                            <div className="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-950 dark:bg-amber-950 dark:text-amber-50">
                                <p className="font-semibold">{t('Still pending before a decision')}</p>
                                <ul className="mt-1 list-disc space-y-0.5 pl-4">
                                    {data.pending.map((x) => (
                                        <li key={x}>{x}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        {data.safety.length > 0 && (
                            <ul className="list-disc space-y-0.5 pl-5 text-xs text-red-800 dark:text-red-300">
                                {data.safety.map((x) => (
                                    <li key={x}>{x}</li>
                                ))}
                            </ul>
                        )}
                        <div className="flex flex-wrap items-center gap-2">
                            {canUse && data.recommended && data.recommended.selectable && (!technologist || data.recommended.standingEligible) && (
                                <Button size="sm" onClick={() => onUse(data.recommended!.id)} disabled={!!outdated}>
                                    {t('Use this protocol in my decision')}
                                </Button>
                            )}
                            {data.alternatives.length > 0 && (
                                <Button size="sm" variant="ghost" onClick={() => setShowAlt((v) => !v)} aria-expanded={showAlt}>
                                    {showAlt ? t('Hide alternatives') : t('Alternatives (:n)', { n: data.alternatives.length })}
                                </Button>
                            )}
                        </div>
                        {showAlt && (
                            <ul className="divide-y rounded-md border text-xs">
                                {data.alternatives.map((a) => (
                                    <li key={a.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-1.5">
                                        <span>
                                            <span className="font-medium">{a.name}</span>{' '}
                                            <span className="text-muted-foreground">
                                                {a.code} · {contrast(a.contrast)}
                                            </span>
                                        </span>
                                        <span className="text-muted-foreground">
                                            {a.fit === 'match'
                                                ? t('fits the order')
                                                : a.fit === 'needs_modification'
                                                  ? t('differs from the order: needs a documented modification')
                                                  : t('not approved: cannot be selected')}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <p className="text-muted-foreground text-[11px]">
                            {data.origin === 'ai'
                                ? t(
                                      'Suggested by Marie (AI) from the approved institutional catalog. You decide; nothing is approved or assigned automatically.',
                                  )
                                : t('Rule-based suggestion (AI unavailable or not used). You decide; nothing is approved or assigned automatically.')}
                            {outdated ? ' ' + t('The case changed: re-evaluating.') : ''}
                        </p>
                    </>
                )}
            </div>
        </section>
    );
}
