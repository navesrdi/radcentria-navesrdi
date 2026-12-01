import { Panel, Textarea } from '@/components/rc/fields';
import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { type EvidenceCard } from '@/types/case';
import { Head, router, usePage } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, CircleHelp, ExternalLink, FileText, History, ShieldAlert, Sparkles } from 'lucide-react';
import { useState } from 'react';

interface Field {
    value: string | null;
    state: 'documented' | 'unknown' | 'conflicting' | 'verified';
    excerpt: string | null;
    note?: string;
    verifiedBy?: string;
}
interface Adaptation {
    id: string;
    text: string;
    rationale: string;
    refs: string[];
    status: string;
}
interface Proposal {
    orderVersion: number;
    status: string;
    generator: string;
    requested: string;
    question: string | null;
    base: { code: string; name: string; status: string; selectable: boolean } | null;
    adaptations: Adaptation[];
    missing: string[];
    conflicts: string[];
    questions: string[];
    limitations: string[];
    safety: string[];
    decision: { action: string; by: string; role: string; at: string; note: string; accepted: string[] } | null;
}
interface Props {
    order: {
        id: number;
        reference: string;
        source: string;
        fhir_version: string | null;
        raw_text: string;
        status: string;
        version: number;
        fields: Record<string, Field>;
        proposal: Proposal | null;
        history: { at: string; by: string; event: string; version: number; note?: string | null }[];
    };
    sources: EvidenceCard[];
    role: string;
    [key: string]: unknown;
}

const STATE_CLS: Record<string, string> = {
    documented: 'bg-teal-50 text-teal-900 ring-teal-400 dark:bg-teal-950 dark:text-teal-100',
    verified: 'bg-sky-50 text-sky-950 ring-sky-400 dark:bg-sky-950 dark:text-sky-50',
    unknown: 'bg-neutral-100 text-neutral-800 ring-neutral-300 dark:bg-neutral-800 dark:text-neutral-100',
    conflicting: 'bg-red-50 text-red-900 ring-red-400 dark:bg-red-950 dark:text-red-100',
};
const FIELD_LABELS: Record<string, string> = {
    modality: 'Modality',
    body_region: 'Body region',
    laterality: 'Laterality',
    contrast_requested: 'Contrast requested',
    indication: 'Clinical indication',
    hypothesis: 'Diagnostic hypothesis',
    priority: 'Priority',
    requester: 'Requesting physician',
};

/** Order review: original requisition beside what was understood, then the Protocol Proposal Card. */
export default function Order() {
    const t = useT();
    const { order, sources, role } = usePage<Props>().props;
    const p = order.proposal;
    const [accepted, setAccepted] = useState<string[]>([]);
    const [note, setNote] = useState('');
    const [edit, setEdit] = useState<string | null>(null);
    const [value, setValue] = useState('');
    const [amend, setAmend] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const send = (url: string, data: Record<string, unknown>) => {
        setBusy(true);
        router.post(url, { version: order.version, ...data } as never, {
            preserveScroll: true,
            onSuccess: () => {
                setEdit(null);
                setAmend(null);
                setNote('');
            },
            onFinish: () => setBusy(false),
        });
    };
    const decide = (action: string) => send(route('orders.decide', order.id), { action, accepted, note });

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Imaging orders'), href: route('orders.index') },
                { title: order.reference, href: route('orders.show', order.id) },
            ]}
        >
            <Head title={order.reference} />
            <div className="space-y-4 p-4 lg:p-6">
                <div>
                    <h1 className="text-xl font-semibold">
                        {order.reference} · {t(order.status.replace(/_/g, ' '))}
                    </h1>
                    <p className="text-muted-foreground text-xs">
                        {t(order.source.replace('_', ' '))}
                        {order.fhir_version && ` · FHIR ${order.fhir_version}`} · {t('version :n', { n: order.version })}
                    </p>
                </div>
                <div className="grid gap-4 lg:grid-cols-2">
                    <Panel title={t('Original requisition (preserved, never overwritten)')} id="orig-h">
                        <p lang="en" className="text-sm whitespace-pre-wrap" data-i18n-skip>
                            {order.raw_text}
                        </p>
                        {amend === null ? (
                            <Button size="sm" variant="outline" className="mt-3" onClick={() => setAmend(order.raw_text)}>
                                {t('Amend requisition (new version)')}
                            </Button>
                        ) : (
                            <div className="mt-3 space-y-2">
                                <label htmlFor="amend" className="text-xs font-medium">
                                    {t('Amended requisition: the previous text stays in the history and the current proposal is invalidated')}
                                </label>
                                <Textarea id="amend" rows={4} value={amend} onChange={(e) => setAmend(e.target.value)} />
                                <Button
                                    size="sm"
                                    disabled={busy || !amend.trim()}
                                    onClick={() => send(route('orders.amend', order.id), { text: amend })}
                                >
                                    {t('Save new version')}
                                </Button>
                            </div>
                        )}
                    </Panel>
                    <Panel title={t('What was understood')} id="fields-h">
                        <dl className="space-y-2 text-sm">
                            {Object.entries(order.fields ?? {}).map(([k, f]) => (
                                <div key={k} className="rounded border p-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <dt className="font-medium">{t(FIELD_LABELS[k] ?? k)}</dt>
                                        <span className={`rounded px-1.5 py-0.5 text-[11px] font-semibold ring-1 ${STATE_CLS[f.state]}`}>
                                            {f.state === 'conflicting' && <AlertTriangle className="mr-0.5 inline size-3" aria-hidden />}
                                            {t(f.state)}
                                        </span>
                                    </div>
                                    <dd>
                                        {f.value ?? '—'}
                                        {f.excerpt && (
                                            <span className="text-muted-foreground block text-xs" lang="en">
                                                {t('From the requisition:')} “{f.excerpt}”
                                            </span>
                                        )}
                                        {f.note && <span className="block text-xs text-amber-800 dark:text-amber-300">{t(f.note)}</span>}
                                        {f.verifiedBy && (
                                            <span className="text-muted-foreground block text-xs">
                                                {t('Verified by :name', { name: f.verifiedBy })}
                                            </span>
                                        )}
                                        {k !== 'hypothesis' &&
                                            k !== 'requester' &&
                                            (edit === k ? (
                                                <span className="mt-1 flex gap-1">
                                                    <input
                                                        aria-label={t(FIELD_LABELS[k] ?? k)}
                                                        className="bg-background rounded border px-2 py-1 text-sm"
                                                        value={value}
                                                        onChange={(e) => setValue(e.target.value)}
                                                    />
                                                    <Button
                                                        size="sm"
                                                        disabled={busy}
                                                        onClick={() => send(route('orders.verify', order.id), { field: k, value })}
                                                    >
                                                        {t('Confirm')}
                                                    </Button>
                                                </span>
                                            ) : (
                                                <button
                                                    type="button"
                                                    className="text-brand-teal mt-1 block text-xs underline dark:text-teal-300"
                                                    onClick={() => {
                                                        setEdit(k);
                                                        setValue(f.value ?? '');
                                                    }}
                                                >
                                                    {t('Confirm or correct')}
                                                </button>
                                            ))}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        <p className="text-muted-foreground mt-2 text-xs">
                            {t('Sex, renal function, pregnancy, allergies, laterality and contrast authorization are never inferred.')}
                        </p>
                    </Panel>
                </div>

                {p && (
                    <section aria-labelledby="proposal-h" className="rounded-xl border-2 border-sky-400 p-4">
                        <h2 id="proposal-h" className="flex items-center gap-1.5 text-lg font-semibold">
                            <Sparkles className="size-5" aria-hidden /> {t('Protocol Proposal')} · {t(p.status.replace(/_/g, ' '))}
                        </h2>
                        <p className="text-muted-foreground text-xs">
                            {p.generator} · {t('for order version :n', { n: p.orderVersion })}
                        </p>
                        <dl className="mt-3 grid gap-2 text-sm sm:grid-cols-[12rem_1fr]">
                            <dt className="text-muted-foreground">{t('Requested')}</dt>
                            <dd>{p.requested}</dd>
                            <dt className="text-muted-foreground">{t('Clinical question')}</dt>
                            <dd lang="en">{p.question ?? '—'}</dd>
                            <dt className="text-muted-foreground">{t('Base protocol')}</dt>
                            <dd>
                                {p.base ? (
                                    <>
                                        <span lang="en">
                                            {p.base.code} — {p.base.name}
                                        </span>{' '}
                                        {p.base.selectable ? (
                                            <span className="text-xs text-teal-800 dark:text-teal-300">
                                                <CheckCircle2 className="inline size-3.5" aria-hidden /> {t('approved institutional protocol')}
                                            </span>
                                        ) : (
                                            <span className="text-xs text-amber-800 dark:text-amber-300">
                                                <ShieldAlert className="inline size-3.5" aria-hidden /> {t('DRAFT: not usable for acquisition')}
                                            </span>
                                        )}
                                    </>
                                ) : (
                                    t('None proposed')
                                )}
                            </dd>
                        </dl>
                        {p.adaptations.length > 0 && (
                            <fieldset className="mt-3 rounded-md border p-3">
                                <legend className="px-1 text-sm font-semibold">
                                    {t('Proposed adaptations (accept each one explicitly; none pre-selected)')}
                                </legend>
                                <ul className="space-y-2">
                                    {p.adaptations.map((a) => (
                                        <li key={a.id} className="flex items-start gap-2 text-sm">
                                            <input
                                                id={`ad-${a.id}`}
                                                type="checkbox"
                                                className="mt-0.5 size-5 shrink-0"
                                                checked={accepted.includes(a.id)}
                                                onChange={(e) =>
                                                    setAccepted(e.target.checked ? [...accepted, a.id] : accepted.filter((x) => x !== a.id))
                                                }
                                            />
                                            <label htmlFor={`ad-${a.id}`}>
                                                {a.text}
                                                <span className="text-muted-foreground block text-xs">
                                                    {t('Why:')} {a.rationale} · {t(a.status)}
                                                </span>
                                            </label>
                                        </li>
                                    ))}
                                </ul>
                            </fieldset>
                        )}
                        {(
                            [
                                { title: 'Information still needed', items: p.questions, Icon: CircleHelp },
                                { title: 'Limitations', items: p.limitations, Icon: AlertTriangle },
                                { title: 'Safety reviews that still apply', items: p.safety, Icon: ShieldAlert },
                            ] as const
                        ).map(({ title, items, Icon }) =>
                            items.length ? (
                                <div key={title} className="mt-3">
                                    <p className="flex items-center gap-1 text-sm font-semibold">
                                        <Icon className="size-4" aria-hidden /> {t(title)}
                                    </p>
                                    <ul className="mt-1 ml-5 list-disc text-sm">
                                        {items.map((x, i) => (
                                            <li key={i}>{x}</li>
                                        ))}
                                    </ul>
                                </div>
                            ) : null,
                        )}
                        {sources.length > 0 && (
                            <ul className="mt-3 space-y-1 text-sm">
                                {sources.map((s) => (
                                    <li key={s.id}>
                                        <a
                                            href={s.url}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex items-center gap-1 underline"
                                            lang="en"
                                        >
                                            <ExternalLink className="size-3.5" aria-hidden /> {s.title}
                                        </a>
                                        <span className="text-muted-foreground text-xs">
                                            {' '}
                                            · {s.organization} · {t('DRAFT — not clinically reviewed')}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {p.decision ? (
                            <p className="mt-3 rounded bg-sky-50 p-2 text-sm dark:bg-sky-950">
                                {t(':action by :by (:role) · :at', {
                                    action: t(p.decision.action),
                                    by: p.decision.by,
                                    role: t(p.decision.role),
                                    at: formatDateTime(p.decision.at),
                                })}{' '}
                                — {p.decision.note}
                            </p>
                        ) : (
                            !['cancelled', 'suspended'].includes(order.status) && (
                                <div className="mt-4 space-y-2">
                                    <label htmlFor="decision-note" className="text-xs font-medium">
                                        {t('Note (required; recorded with your name)')}
                                    </label>
                                    <Textarea id="decision-note" rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
                                    <div className="flex flex-wrap gap-2">
                                        <Button size="sm" disabled={busy || !note.trim() || !p.base?.selectable} onClick={() => decide('approve')}>
                                            {t('Approve proposal')}
                                        </Button>
                                        <Button size="sm" variant="outline" disabled={busy} onClick={() => decide('forward')}>
                                            {t('Forward to the radiologist')}
                                        </Button>
                                        <Button size="sm" variant="outline" disabled={busy || !note.trim()} onClick={() => decide('clarify')}>
                                            {t('Ask the requesting physician')}
                                        </Button>
                                        <Button size="sm" variant="outline" disabled={busy || !note.trim()} onClick={() => decide('reject')}>
                                            {t('Reject proposal')}
                                        </Button>
                                        <Button size="sm" variant="outline" disabled={busy || !note.trim()} onClick={() => decide('cancel')}>
                                            {t('Cancel order')}
                                        </Button>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        {role === 'technologist'
                                            ? t(
                                                  'Standing protocol: you may approve a proposal without adaptations on an approved protocol; anything else goes to the radiologist.',
                                              )
                                            : t(
                                                  'Approving confirms the protocol plan only. It never authorizes contrast, an implant or the acquisition: the case workflow and the safety guard still decide.',
                                              )}
                                    </p>
                                </div>
                            )
                        )}
                    </section>
                )}

                <details className="text-sm">
                    <summary className="flex cursor-pointer items-center gap-1 font-medium">
                        <History className="size-4" aria-hidden /> {t('History (:n)', { n: order.history?.length ?? 0 })}
                    </summary>
                    <ol className="mt-2 space-y-1">
                        {(order.history ?? []).map((h, i) => (
                            <li key={i} className="text-muted-foreground text-xs">
                                <FileText className="mr-1 inline size-3" aria-hidden />
                                {formatDateTime(h.at)} · v{h.version} · {h.by} · {t(h.event.replace(/_/g, ' '))}
                                {h.note ? ` · ${h.note}` : ''}
                            </li>
                        ))}
                    </ol>
                </details>
            </div>
        </AppLayout>
    );
}
