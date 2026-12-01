import { EvidenceCardView } from '@/components/rc/evidence-card';
import { DraftBadge } from '@/components/rc/status';
import AppLayout from '@/layouts/app-layout';
import { type EvidenceCard } from '@/types/case';
import { Head, usePage } from '@inertiajs/react';

import { t } from '@/lib/i18n';
interface RuleSet {
    id: string;
    version: string;
    title: string;
    status: string;
    thresholds: Record<string, number>;
    rules: {
        id: string;
        version: string;
        inputs: string[];
        outcome: string;
        message: string;
        sources: { sourceId: string; section: string }[];
        status: string;
    }[];
}

export default function Evidence() {
    const { evidence, ruleset } = usePage<{ evidence: EvidenceCard[]; ruleset: RuleSet }>().props;
    return (
        <AppLayout breadcrumbs={[{ title: t('Evidence & rules'), href: '/evidence' }]}>
            <Head title={t('Evidence & rules')} />
            <div className="space-y-6 p-4 lg:p-6">
                <section>
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-xl font-semibold">{ruleset.title}</h1>
                        <span className="text-muted-foreground text-sm">
                            {ruleset.id} {ruleset.version}
                        </span>
                        {ruleset.status !== 'APPROVED' && <DraftBadge>{t('Rule set pending clinical approval')}</DraftBadge>}
                    </div>
                    <p className="text-muted-foreground mt-1 text-sm">
                        {t('Deterministic rules evaluated in code (not by the AI). Thresholds:')}{' '}
                        {Object.entries(ruleset.thresholds)
                            .map(([k, v]) => `${k} = ${v}`)
                            .join(' · ')}
                    </p>
                    <div className="bg-card mt-3 overflow-x-auto rounded-lg border">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/60 text-muted-foreground text-left text-xs">
                                <tr>
                                    <th className="px-3 py-2">{t('Rule')}</th>
                                    <th className="px-3 py-2">{t('Outcome')}</th>
                                    <th className="px-3 py-2">{t('Message')}</th>
                                    <th className="px-3 py-2">{t('Sources')}</th>
                                    <th className="px-3 py-2">{t('Status')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {ruleset.rules.map((r) => (
                                    <tr key={r.id}>
                                        <td className="px-3 py-2 font-mono text-xs">{r.id}</td>
                                        <td className="px-3 py-2 text-xs">{r.outcome}</td>
                                        <td className="px-3 py-2 text-xs">{r.message}</td>
                                        <td className="px-3 py-2 text-xs">{r.sources.map((s) => s.sourceId).join(', ') || '—'}</td>
                                        <td className="px-3 py-2 text-xs">{r.status === 'DRAFT' ? t('DRAFT') : r.status}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
                <section>
                    <h2 className="text-lg font-semibold">{t('Curated evidence catalog')}</h2>
                    <p className="text-muted-foreground text-sm">
                        {t(
                            'Short paraphrased summaries with links — no full manuals or long excerpts. Any reference not in this catalog is removed from AI answers.',
                        )}
                    </p>
                    <div className="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {evidence.map((e) => (
                            <EvidenceCardView key={e.id} card={e} />
                        ))}
                    </div>
                </section>
            </div>
        </AppLayout>
    );
}
