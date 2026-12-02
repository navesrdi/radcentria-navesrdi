import { FollowupCard, type FollowupItemView } from '@/components/rc/case/aftersign-panel';
import { Panel } from '@/components/rc/fields';
import AppLayout from '@/layouts/app-layout';
import { Head, Link, usePage, usePoll } from '@inertiajs/react';
import { ChevronRight, Inbox } from 'lucide-react';

import { t } from '@/lib/i18n';
interface Props {
    reportsPending: { caseId: number; caseReference: string; patient: string }[];
    awaitingApproval: FollowupItemView[];
    readyToSend: FollowupItemView[];
    awaitingAck: FollowupItemView[];
    followUpPending: FollowupItemView[];
    overdue: FollowupItemView[];
    amendmentFlags: FollowupItemView[];
    demoInbox: FollowupItemView[];
    canAcknowledge: boolean;
    [key: string]: unknown;
}

function Section({
    title,
    items,
    canEdit,
    canAcknowledge,
    empty,
}: {
    title: string;
    items: FollowupItemView[];
    canEdit: boolean;
    canAcknowledge: boolean;
    empty: string;
}) {
    return (
        <Panel title={`${title} (${items.length})`} id={title.replace(/\W+/g, '-').toLowerCase()}>
            {items.length === 0 ? (
                <p className="text-muted-foreground text-sm">{empty}</p>
            ) : (
                <ul className="space-y-2">
                    {items.map((i) => (
                        <FollowupCard key={i.id} item={i} canEdit={canEdit} canAcknowledge={canAcknowledge} showCase />
                    ))}
                </ul>
            )}
        </Panel>
    );
}

export default function AfterSignDashboard() {
    const p = usePage<Props>().props;
    const { auth } = usePage<{ auth: { user: { role: string } } }>().props;
    const isRad = auth.user.role === 'radiologist';
    usePoll(10000);

    return (
        <AppLayout breadcrumbs={[{ title: t('AfterSign follow-up'), href: '/aftersign' }]}>
            <Head title={t('AfterSign follow-up')} />
            <div className="min-w-0 space-y-4 p-4 lg:p-6">
                <div>
                    <h1 className="text-xl font-semibold">{t('AfterSign — closing the imaging care loop')}</h1>
                    <p className="text-muted-foreground text-sm">
                        {t('Synthetic reports · in-platform communication only · AI drafts, clinicians decide')}
                    </p>
                    <details className="group mt-1 text-xs">
                        <summary className="text-brand-teal focus-visible:ring-ring inline-flex cursor-pointer list-none items-center gap-1 rounded font-medium focus-visible:ring-2 focus-visible:outline-none [&::-webkit-details-marker]:hidden">
                            <ChevronRight className="size-3.5 transition-transform group-open:rotate-90" aria-hidden />
                            {t('How AfterSign works')}
                        </summary>
                        <p className="text-muted-foreground mt-1 max-w-3xl pl-4.5">
                            {t(
                                'From the signed report to an acknowledged, tracked follow-up. Drafts come from the AI or deterministic rules and always quote the report; a clinician approves every communication. Nothing leaves the platform: the referring physician is simulated by the labeled demo inbox below.',
                            )}
                        </p>
                    </details>
                </div>

                <dl className="grid grid-cols-2 gap-2 min-[400px]:grid-cols-3 sm:grid-cols-6">
                    {[
                        [t('Reports to sign'), p.reportsPending.length],
                        [t('Awaiting approval'), p.awaitingApproval.length],
                        [t('Ready to send'), p.readyToSend.length],
                        [t('Awaiting acknowledgment'), p.awaitingAck.length],
                        [t('Follow-up pending'), p.followUpPending.length],
                        [t('Overdue'), p.overdue.length],
                    ].map(([l, n]) => (
                        <div key={l} className="bg-card flex min-w-0 flex-col-reverse rounded-lg border px-3 py-2">
                            <dt className="text-muted-foreground text-[11px] leading-tight [overflow-wrap:anywhere]">{l}</dt>
                            <dd className="text-lg font-semibold">{n}</dd>
                        </div>
                    ))}
                </dl>

                {p.amendmentFlags.length > 0 && (
                    <Section
                        title={t('Amended after communication — review')}
                        items={p.amendmentFlags}
                        canEdit={isRad}
                        canAcknowledge={p.canAcknowledge}
                        empty=""
                    />
                )}

                <Panel title={`${t('Reports awaiting signature')} (${p.reportsPending.length})`} id="reports-pending">
                    {p.reportsPending.length === 0 ? (
                        <p className="text-muted-foreground text-sm">{t('No completed exams without a signed report.')}</p>
                    ) : (
                        <ul className="space-y-1 text-sm">
                            {p.reportsPending.map((r) => (
                                <li key={r.caseId} className="[overflow-wrap:anywhere]">
                                    <Link href={route('cases.show', r.caseId)} className="text-brand-teal hover:underline">
                                        {r.patient} · {r.caseReference}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
                <Section
                    title={t('Recommendations awaiting approval')}
                    items={p.awaitingApproval}
                    canEdit={isRad}
                    canAcknowledge={p.canAcknowledge}
                    empty={t('Nothing to review.')}
                />
                <Section
                    title={t('Approved, not yet sent')}
                    items={p.readyToSend}
                    canEdit={isRad}
                    canAcknowledge={p.canAcknowledge}
                    empty={t('Nothing waiting to be sent.')}
                />
                <Section
                    title={t('Communicated, awaiting acknowledgment')}
                    items={p.awaitingAck}
                    canEdit={isRad}
                    canAcknowledge={p.canAcknowledge}
                    empty={t('No unacknowledged communications.')}
                />
                <Section
                    title={t('Follow-up responsibilities')}
                    items={p.followUpPending}
                    canEdit={isRad}
                    canAcknowledge={p.canAcknowledge}
                    empty={t('No pending follow-up.')}
                />

                <Panel
                    title={t('Demo inbox — referring physician (simulated)')}
                    id="demo-inbox"
                    actions={
                        <span className="text-muted-foreground inline-flex min-w-0 items-center gap-1 text-xs">
                            <Inbox className="size-3.5 shrink-0" aria-hidden /> {t('No real email, SMS or messaging is sent')}
                        </span>
                    }
                >
                    <p className="text-muted-foreground mb-2 text-xs">
                        {t(
                            "Demo inbox: in a real deployment this message would be delivered through the institution's existing systems (for example the EHR in-basket), after integration and validation.",
                        )}
                    </p>
                    {p.demoInbox.length === 0 ? (
                        <p className="text-muted-foreground text-sm">{t('No messages yet.')}</p>
                    ) : (
                        <ul className="space-y-2">
                            {p.demoInbox.map((i) => (
                                <FollowupCard key={i.id} item={i} canEdit={false} canAcknowledge={p.canAcknowledge} showCase />
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </AppLayout>
    );
}
