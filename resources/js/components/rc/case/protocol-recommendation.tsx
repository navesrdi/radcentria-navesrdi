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
    status: 'ready_for_review' | 'needs_review' | 'needs_info' | 'no_match' | 'not_applicable';
    origin: 'ai' | 'deterministic';
    recommended: Candidate | null;
    rationale: string;
    factors: string[];
    pending: string[];
    safety: string[];
    alternatives: Candidate[];
    /** Approved protocols that differ from the request: only a radiologist's documented modification can use them. */
    modificationOptions: Candidate[];
    caseVersion: number;
    cached: boolean;
    /** Another evaluation of the same case state was in progress: rule-based answer shown, no second model call. */
    busy?: boolean;
}

/**
 * Marie's protocol recommendation: one suggested protocol from the institution's approved catalog, why, what is still
 * pending and the safety points, re-evaluated when the case version changes (the server caches per version and safety
 * facts, so polling never triggers a new model call). Only an approved protocol fully compatible with the request is
 * ever recommended; approved protocols that differ from the order are a separate, collapsed "possible modification"
 * list. Order: recommendation, why, safety, missing information, "use" (only fills the choice in the decision form: the
 * radiologist still picks the decision and submits it), then alternatives and modifications. Renders nothing outside
 * protocol review states (server answers not_applicable).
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
    const [showMod, setShowMod] = useState(false);
    const reqId = useRef(0);

    /** refresh: "Re-evaluate" asks the server to retry the AI after a rule-based fallback (rate-limited server-side). */
    const load = (refresh = false) => {
        const mine = ++reqId.current;
        setLoading(true);
        setError(false);
        fetch(route('cases.protocol-recommendation', caseId) + (refresh ? '?refresh=1' : ''), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then((r) => (r.ok ? r.json() : Promise.reject(r.status)))
            .then((d: Recommendation) => mine === reqId.current && setData(d))
            .catch(() => mine === reqId.current && setError(true))
            .finally(() => mine === reqId.current && setLoading(false));
    };
    // Re-evaluated only when the case version changes (a new fact, order change or decision bumps it).
    // eslint-disable-next-line react-hooks/exhaustive-deps -- load only reads caseId; refetch on case/version change
    useEffect(() => load(), [caseId, caseVersion]);

    const tone: Record<Recommendation['status'], Tone> = {
        ready_for_review: 'done',
        needs_review: 'pending',
        needs_info: 'pending',
        no_match: 'review',
        not_applicable: 'neutral',
    };
    const statusLabel: Record<Recommendation['status'], string> = {
        ready_for_review: t('Ready for your review'),
        needs_review: t('Review the open points first'),
        needs_info: t('Information needed'),
        no_match: t('No approved protocol fits'),
        not_applicable: '',
    };
    const contrast = (c: string) =>
        c === 'none' ? t('no contrast') : c === 'iv_gadolinium' ? t('IV gadolinium-based contrast') : t('IV iodinated contrast');
    const outdated = data && data.caseVersion !== caseVersion;
    // Outside protocol review (e.g. protocol already assigned, acquisition): nothing to recommend.
    if (data?.status === 'not_applicable') {
        return null;
    }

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
                        onClick={() => load(true)}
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
                        {(data.rationale || data.factors.length > 0) && (
                            <div>
                                <h3 className="text-xs font-semibold">{data.recommended ? t('Why this protocol?') : t('Why no protocol?')}</h3>
                                {data.rationale && <p className="mt-0.5">{data.rationale}</p>}
                                {data.factors.length > 0 && (
                                    <ul className="text-muted-foreground mt-1 list-disc space-y-0.5 pl-5 text-xs">
                                        {data.factors.map((f) => (
                                            <li key={f}>{f}</li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        )}
                        {data.safety.length > 0 && (
                            <div>
                                <h3 className="text-xs font-semibold">{t('Safety considerations')}</h3>
                                <ul className="mt-1 list-disc space-y-0.5 pl-5 text-xs text-red-800 dark:text-red-300">
                                    {data.safety.map((x) => (
                                        <li key={x}>{x}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        {data.pending.length > 0 && (
                            <div className="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-950 dark:bg-amber-950 dark:text-amber-50">
                                <h3 className="font-semibold">{t('Missing information')}</h3>
                                <ul className="mt-1 list-disc space-y-0.5 pl-4">
                                    {data.pending.map((x) => (
                                        <li key={x}>{x}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        {canUse && data.recommended && data.recommended.selectable && (!technologist || data.recommended.standingEligible) && (
                            <div>
                                <Button size="sm" onClick={() => onUse(data.recommended!.id)} disabled={!!outdated}>
                                    {t('Use this protocol in my decision')}
                                </Button>
                            </div>
                        )}
                        {(data.alternatives.length > 0 || data.modificationOptions.length > 0) && (
                            <div className="flex flex-wrap items-center gap-2">
                                {data.alternatives.length > 0 && (
                                    <Button size="sm" variant="ghost" onClick={() => setShowAlt((v) => !v)} aria-expanded={showAlt}>
                                        {showAlt ? t('Hide alternatives') : t('Alternatives (:n)', { n: data.alternatives.length })}
                                    </Button>
                                )}
                                {data.modificationOptions.length > 0 && (
                                    <Button size="sm" variant="ghost" onClick={() => setShowMod((v) => !v)} aria-expanded={showMod}>
                                        {showMod
                                            ? t('Hide possible protocol modifications')
                                            : t('Possible protocol modification (:n)', { n: data.modificationOptions.length })}
                                    </Button>
                                )}
                            </div>
                        )}
                        {showAlt && data.alternatives.length > 0 && (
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
                                            {a.fit === 'match' ? t('fits the order') : t('not approved: cannot be selected')}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {showMod && data.modificationOptions.length > 0 && (
                            <div className="rounded-md border border-dashed text-xs">
                                <p className="text-muted-foreground px-3 pt-2">
                                    {t("Requires the radiologist's documented decision; the order would differ.")}
                                </p>
                                <ul className="divide-y">
                                    {data.modificationOptions.map((a) => (
                                        <li key={a.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-1.5">
                                            <span>
                                                <span className="font-medium">{a.name}</span>{' '}
                                                <span className="text-muted-foreground">
                                                    {a.code} · {contrast(a.contrast)}
                                                </span>
                                            </span>
                                            <span className="text-muted-foreground">
                                                {t('differs from the order: needs a documented modification')}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        <p className="text-muted-foreground text-[11px]">
                            {data.origin === 'ai'
                                ? t(
                                      'Suggested by Marie (AI) from the approved institutional catalog. You decide; nothing is approved or assigned automatically.',
                                  )
                                : t('Rule-based suggestion (AI unavailable or not used). You decide; nothing is approved or assigned automatically.')}
                            {data.busy ? ' ' + t('Another evaluation is in progress: rule-based suggestion shown.') : ''}
                            {outdated ? ' ' + t('The case changed: re-evaluating.') : ''}
                        </p>
                    </>
                )}
            </div>
        </section>
    );
}
