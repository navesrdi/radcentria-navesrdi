import { Panel } from '@/components/rc/fields';
import { MarieAvatar } from '@/components/rc/marie';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { type Protocol } from '@/types/case';
import { Head, usePage } from '@inertiajs/react';
import { CheckCircle2, Clock, OctagonAlert, Search } from 'lucide-react';
import { useId, useMemo, useState } from 'react';

interface Module {
    key: string;
    modality: string;
    title: string;
    status: 'implemented' | 'planned';
    detail: string;
}

interface Props {
    protocols: Protocol[];
    modalities: string[];
    modules: Module[];
    [key: string]: unknown;
}

const modalityName: Record<string, string> = { CT: 'Computed tomography', MR: 'Magnetic resonance imaging', US: 'Ultrasound', XR: 'Radiography' };

function StatusBadge({ status }: { status: string }) {
    const t = useT();
    const approved = status === 'APPROVED';
    const Icon = approved ? CheckCircle2 : OctagonAlert;
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[11px] font-semibold',
                approved
                    ? 'bg-teal-50 text-teal-900 dark:bg-teal-950 dark:text-teal-100'
                    : 'border border-dashed border-amber-400 bg-amber-50 text-amber-900 dark:bg-amber-950 dark:text-amber-100',
            )}
        >
            <Icon className="size-3" aria-hidden /> {approved ? t('Approved for this demo (synthetic)') : t('DRAFT — not reviewed, not selectable')}
        </span>
    );
}

/**
 * Institution protocol library, by modality: search, filter and review status. Only APPROVED entries can be
 * selected in the workflow or used by Marie; placeholders show the multimodality structure, not clinical content.
 */
export default function Protocols() {
    const t = useT();
    const { protocols, modalities, modules } = usePage<Props>().props;
    const [query, setQuery] = useState('');
    const [modality, setModality] = useState<string>('ALL');
    const searchId = useId();

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return protocols.filter(
            (p) =>
                (modality === 'ALL' || p.modality === modality) &&
                (!q || [p.code, p.name, p.bodyRegion, p.indications].some((f) => (f ?? '').toLowerCase().includes(q))),
        );
    }, [protocols, query, modality]);

    const count = (m: string) => protocols.filter((p) => m === 'ALL' || p.modality === m).length;

    return (
        <AppLayout breadcrumbs={[{ title: t('Protocol library'), href: '/protocols' }]}>
            <Head title={t('Protocol library')} />
            <div className="space-y-4 p-4 lg:p-6">
                <div>
                    <h1 className="text-xl font-semibold">{t('Institution protocol library')}</h1>
                    <p className="text-muted-foreground text-sm">
                        {t(
                            'Demo protocols — synthetic. Acquisition parameters are site-defined and not provided. Questions outside this library are answered with an abstention and routed to a radiologist.',
                        )}
                    </p>
                </div>

                <div className="bg-card flex flex-col gap-3 rounded-xl border p-3 sm:flex-row sm:items-end sm:justify-between">
                    <div className="min-w-0 flex-1">
                        <label htmlFor={searchId} className="text-xs font-medium">
                            {t('Search protocols')}
                        </label>
                        <div className="relative mt-1">
                            <Search className="text-muted-foreground absolute top-2.5 left-2 size-4" aria-hidden />
                            <input
                                id={searchId}
                                type="search"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder={t('Code, name, region or indication…')}
                                className="border-input bg-background h-9 w-full rounded-md border pr-2 pl-8 text-sm"
                            />
                        </div>
                    </div>
                    <div role="group" aria-label={t('Filter by modality')} className="flex flex-wrap gap-1.5">
                        {['ALL', ...modalities].map((m) => (
                            <button
                                key={m}
                                type="button"
                                aria-pressed={modality === m}
                                onClick={() => setModality(m)}
                                className={cn(
                                    'min-h-8 rounded-full border px-3 text-xs font-medium',
                                    modality === m
                                        ? 'border-brand-navy bg-brand-navy text-white dark:border-teal-300 dark:bg-teal-300 dark:text-neutral-950'
                                        : 'bg-background',
                                )}
                            >
                                {m === 'ALL' ? t('All') : m} ({count(m)})
                            </button>
                        ))}
                    </div>
                </div>

                <p className="text-muted-foreground text-xs" aria-live="polite">
                    {t(':count of :total protocols shown', { count: filtered.length, total: protocols.length })}
                </p>

                {modalities
                    .filter((m) => filtered.some((p) => p.modality === m))
                    .map((m) => (
                        <section key={m} aria-labelledby={`mod-${m}`} className="space-y-2">
                            <h2 id={`mod-${m}`} className="text-sm font-semibold">
                                {m} · {t(modalityName[m] ?? m)}
                            </h2>
                            <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                                {filtered
                                    .filter((p) => p.modality === m)
                                    .map((p) => (
                                        <article
                                            key={p.id}
                                            className={cn('bg-card rounded-xl border p-4', p.status !== 'APPROVED' && 'border-dashed')}
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-1.5">
                                                <p className="font-mono text-xs font-semibold text-teal-700">{p.code}</p>
                                                <StatusBadge status={p.status} />
                                            </div>
                                            <h3 lang="en" className="mt-1 font-semibold">
                                                {p.name}
                                            </h3>
                                            <p lang="en" className="text-muted-foreground mt-1 text-sm">
                                                {p.indications}
                                            </p>
                                            <dl className="mt-2 grid grid-cols-2 gap-1 text-xs">
                                                <dt className="text-muted-foreground">{t('Region')}</dt>
                                                <dd>{p.bodyRegion}</dd>
                                                <dt className="text-muted-foreground">{t('Contrast')}</dt>
                                                <dd>{p.contrast === 'none' ? t('none') : t('IV iodinated')}</dd>
                                                <dt className="text-muted-foreground">{t('Standing-order eligible')}</dt>
                                                <dd>{p.standingEligible ? t('Yes') : t('No')}</dd>
                                                <dt className="text-muted-foreground">{t('Provenance')}</dt>
                                                <dd>{p.synthetic ? t('Synthetic demo content') : t('Institution')}</dd>
                                            </dl>
                                            {p.notes && <p className="text-muted-foreground mt-2 text-xs">{t(p.notes)}</p>}
                                        </article>
                                    ))}
                            </div>
                        </section>
                    ))}
                {filtered.length === 0 && <p className="text-muted-foreground text-sm">{t('No protocols match your search.')}</p>}

                <Panel title={t('Modality modules: implemented and planned')} id="modules-h">
                    <ul className="grid gap-2 md:grid-cols-2">
                        {modules.map((mod) => (
                            <li key={mod.key} className="rounded-lg border p-3 text-sm">
                                <p className="flex flex-wrap items-center gap-1.5 font-medium">
                                    {mod.status === 'implemented' ? (
                                        <CheckCircle2 className="size-4 text-teal-700" aria-hidden />
                                    ) : (
                                        <Clock className="text-muted-foreground size-4" aria-hidden />
                                    )}
                                    {mod.title}
                                    <span className="text-muted-foreground text-xs font-normal">
                                        · {mod.modality === 'ALL' ? t('All modalities') : mod.modality} ·{' '}
                                        {mod.status === 'implemented' ? t('Implemented (DRAFT content)') : t('Planned — not available')}
                                    </span>
                                </p>
                                <p className="text-muted-foreground mt-1 text-xs">{mod.detail}</p>
                            </li>
                        ))}
                    </ul>
                    <p className="text-muted-foreground mt-3 flex items-start gap-1.5 text-xs">
                        <MarieAvatar size={16} />
                        {t(
                            'Marie only uses APPROVED protocols of the case modality. DRAFT and placeholder entries are never selectable and never used for answers.',
                        )}
                    </p>
                </Panel>
            </div>
        </AppLayout>
    );
}
