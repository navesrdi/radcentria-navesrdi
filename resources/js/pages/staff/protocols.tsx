import AppLayout from '@/layouts/app-layout';
import { type Protocol } from '@/types/case';
import { Head, usePage } from '@inertiajs/react';

import { t } from '@/lib/i18n';
export default function Protocols() {
    const { protocols } = usePage<{ protocols: Protocol[] }>().props;
    return (
        <AppLayout breadcrumbs={[{ title: t('Protocols'), href: '/protocols' }]}>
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
                <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    {protocols.map((p) => (
                        <article key={p.id} className="bg-card rounded-xl border p-4">
                            <p className="font-mono text-xs font-semibold text-teal-700">{p.code}</p>
                            <h2 className="mt-0.5 font-semibold">{p.name}</h2>
                            <p className="text-muted-foreground mt-1 text-sm">{p.indications}</p>
                            <dl className="mt-2 grid grid-cols-2 gap-1 text-xs">
                                <dt className="text-muted-foreground">{t('Contrast')}</dt>
                                <dd>{p.contrast === 'none' ? 'None' : 'IV iodinated'}</dd>
                                <dt className="text-muted-foreground">{t('Standing-order eligible')}</dt>
                                <dd>{p.standingEligible ? 'Yes' : 'No'}</dd>
                                <dt className="text-muted-foreground">{t('Status')}</dt>
                                <dd>{p.status}</dd>
                            </dl>
                            <p className="text-muted-foreground mt-2 text-xs">{p.notes}</p>
                        </article>
                    ))}
                </div>
            </div>
        </AppLayout>
    );
}
