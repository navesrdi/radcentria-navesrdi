import { Panel, Textarea } from '@/components/rc/fields';
import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { FileInput, FlaskConical, Network } from 'lucide-react';
import { useState } from 'react';

interface Props {
    orders: { id: number; reference: string; source: string; status: string; scenario: string | null; requested: string | null; createdAt: string }[];
    scenarios: { key: string; title: string }[];
    fixtures: string[];
    policy: { presetLabel: string; protocol_assignment_actor: string };
    [key: string]: unknown;
}

/** Imaging Order Intelligence: the journey can start from the requisition, before scheduling and screening. */
export default function Orders() {
    const t = useT();
    const p = usePage<Props>().props;
    const [text, setText] = useState('');
    const [liveId, setLiveId] = useState('');
    const [busy, setBusy] = useState(false);
    const post = (data: Record<string, unknown>, url = route('orders.store')) => {
        setBusy(true);
        router.post(url, data as never, { onFinish: () => setBusy(false) });
    };
    return (
        <AppLayout breadcrumbs={[{ title: t('Imaging orders'), href: route('orders.index') }]}>
            <Head title={t('Imaging orders')} />
            <div className="grid gap-4 p-4 lg:grid-cols-[1fr_22rem] lg:p-6">
                <div className="space-y-4">
                    <div>
                        <h1 className="text-xl font-semibold">{t('Imaging Order Intelligence')}</h1>
                        <p className="text-muted-foreground text-sm">
                            {t(
                                'Receive a requisition, see what was understood (with the exact excerpt), complete what is missing and review a protocol proposal. Synthetic requisitions only. No real patient data.',
                            )}
                        </p>
                        <p className="text-muted-foreground mt-1 text-xs">
                            {p.policy.presetLabel} ·{' '}
                            {p.policy.protocol_assignment_actor === 'radiologist'
                                ? t('the radiologist confirms protocols')
                                : t('the technologist confirms standing protocols; exceptions go to the radiologist')}
                        </p>
                    </div>
                    <Panel title={t('New requisition (free text)')} id="new-order-h">
                        <label htmlFor="order-text" className="sr-only">
                            {t('Requisition text')}
                        </label>
                        <Textarea
                            id="order-text"
                            rows={4}
                            value={text}
                            onChange={(e) => setText(e.target.value)}
                            placeholder={t('e.g. MRI brain. Indication: …')}
                        />
                        <Button className="mt-2" disabled={busy || !text.trim()} onClick={() => post({ mode: 'text', text })}>
                            <FileInput className="size-4" aria-hidden /> {t('Interpret requisition')}
                        </Button>
                    </Panel>
                    <Panel title={t('Orders')} id="orders-h">
                        {p.orders.length === 0 ? (
                            <p className="text-muted-foreground text-sm">{t('No orders yet. Start with a synthetic scenario.')}</p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {p.orders.map((o) => (
                                    <li key={o.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                        <span>
                                            <Link href={route('orders.show', o.id)} className="font-medium underline">
                                                {o.reference}
                                            </Link>{' '}
                                            <span className="text-muted-foreground">
                                                · {o.requested ?? '—'} · {t(o.source.replace('_', ' '))}
                                            </span>
                                        </span>
                                        <span className="text-xs">
                                            {t(o.status.replace(/_/g, ' '))} · {formatDateTime(o.createdAt)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                </div>
                <aside className="space-y-4">
                    <Panel title={t('Synthetic scenarios')} id="scen-h">
                        <ul className="space-y-1.5">
                            {p.scenarios.map((s) => (
                                <li key={s.key}>
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => post({ mode: 'scenario', scenario: s.key })}
                                        className="hover:bg-accent flex w-full items-start gap-1.5 rounded border px-2 py-1.5 text-left text-sm disabled:opacity-60"
                                    >
                                        <FlaskConical className="mt-0.5 size-4 shrink-0" aria-hidden />
                                        <span>
                                            <span className="font-semibold">{s.key}.</span> {s.title}
                                        </span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </Panel>
                    <Panel title={t('FHIR ServiceRequest')} id="fhir-h">
                        <p className="text-muted-foreground text-xs">{t('Local R5 fixtures (synthetic, not a live integration):')}</p>
                        <ul className="mt-1 space-y-1">
                            {p.fixtures.map((f) => (
                                <li key={f}>
                                    <button
                                        type="button"
                                        disabled={busy}
                                        onClick={() => post({ mode: 'fixture', fixture: f })}
                                        className="text-sm underline"
                                    >
                                        {f}
                                    </button>
                                </li>
                            ))}
                        </ul>
                        <p className="text-muted-foreground mt-3 text-xs">
                            {t('Live read from the SIIM server by id (read-only; non-active requests are never imported as active orders):')}
                        </p>
                        <div className="mt-1 flex gap-2">
                            <Input aria-label={t('ServiceRequest id')} value={liveId} onChange={(e) => setLiveId(e.target.value)} />
                            <Button variant="outline" disabled={busy || !liveId.trim()} onClick={() => post({ id: liveId }, route('orders.live'))}>
                                <Network className="size-4" aria-hidden /> {t('Import')}
                            </Button>
                        </div>
                    </Panel>
                </aside>
            </div>
        </AppLayout>
    );
}
