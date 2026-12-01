import { FieldLabel, NativeSelect, Panel, Textarea } from '@/components/rc/fields';
import { formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { type EvidenceCard } from '@/types/case';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, CircleHelp, ExternalLink, FileText, History, OctagonAlert, Plus, Send, ShieldQuestion } from 'lucide-react';
import { useState } from 'react';

interface Doc {
    title: string;
    url: string | null;
    kind: string;
    accessedOn: string | null;
}
interface Implant {
    id: number;
    recordNo: number;
    revision: number;
    status: string;
    category: string;
    patientDescription: string | null;
    manufacturer: string | null;
    model: string | null;
    catalogRef: string | null;
    components: string | null;
    bodyLocation: string | null;
    implantedOn: string | null;
    matchType: string;
    recordedStatus: string;
    conditions: string | null;
    localScanner: string | null;
    documentation: Doc[];
    conflict: boolean;
    conflictNote: string | null;
    verification: string;
    verifiedBy: string | null;
    verifiedAt: string | null;
    verificationNote: string | null;
    author: string | null;
    updatedAt: string | null;
    missing: string[];
}
interface Props {
    case: { id: number; reference: string; examName: string; patient: string; state: string; stateLabel: string; version: number; contrast: string };
    patientReport: { implant: string | null; description: string | null; metal: string | null };
    screening: { status: string; statusLabel: string; ruleset: { id: string; version: string; status: string } };
    blockers: string[];
    implants: Implant[];
    history: Implant[];
    canEdit: boolean;
    canVerify: boolean;
    referAction: { name: string; label: string; blockedReason: string | null } | null;
    sources: EvidenceCard[];
    options: { categories: string[]; statuses: string[]; matchTypes: string[]; docKinds: string[] };
    [key: string]: unknown;
}

const CATEGORY_LABELS: Record<string, string> = {
    cardiac_device: 'Cardiac device (pacemaker, ICD, monitor)',
    neurostimulator: 'Neurostimulator',
    cochlear_implant: 'Cochlear or auditory implant',
    aneurysm_clip: 'Aneurysm clip',
    stent: 'Stent',
    heart_valve: 'Heart valve or annuloplasty ring',
    orthopedic: 'Orthopedic implant',
    infusion_pump: 'Infusion pump or port',
    foreign_body: 'Foreign body / metal fragment',
    other: 'Other',
    unknown: 'Unknown',
};
const STATUS_LABELS: Record<string, string> = {
    MR_SAFE: 'MR Safe (as labeled)',
    MR_CONDITIONAL: 'MR Conditional (as labeled)',
    MR_UNSAFE: 'MR Unsafe (as labeled)',
    UNVERIFIED: 'Not identified / not verified',
};
const MATCH_LABELS: Record<string, string> = {
    exact: 'Exact make and model matched to the documentation',
    generic: 'Generic description only (not enough)',
    none: 'No match yet',
};
const DOC_LABELS: Record<string, string> = {
    manufacturer_labeling: 'Manufacturer labeling / IFU',
    implant_card: 'Patient implant card',
    operative_note: 'Operative or procedure note',
    reference_database: 'Reference database entry (e.g. The List)',
    institutional_policy: 'Institutional MR safety policy',
    other: 'Other',
};

/** Status chip: icon + text, never color alone. */
function VerificationChip({ i }: { i: Implant }) {
    const t = useT();
    if (i.verification === 'VERIFIED')
        return (
            <span className="inline-flex items-center gap-1 rounded bg-teal-50 px-1.5 py-0.5 text-xs font-semibold text-teal-900 ring-1 ring-teal-400 dark:bg-teal-950 dark:text-teal-100">
                <CheckCircle2 className="size-3.5" aria-hidden /> {t('Verified by :name', { name: i.verifiedBy ?? '—' })}
            </span>
        );
    if (i.conflict)
        return (
            <span className="inline-flex items-center gap-1 rounded bg-red-50 px-1.5 py-0.5 text-xs font-semibold text-red-900 ring-1 ring-red-400 dark:bg-red-950 dark:text-red-100">
                <OctagonAlert className="size-3.5" aria-hidden /> {t('Conflict recorded')}
            </span>
        );
    return (
        <span className="inline-flex items-center gap-1 rounded bg-amber-50 px-1.5 py-0.5 text-xs font-semibold text-amber-950 ring-1 ring-amber-400 dark:bg-amber-950 dark:text-amber-50">
            <ShieldQuestion className="size-3.5" aria-hidden /> {t('Not verified')}
        </span>
    );
}

const empty = {
    category: 'unknown',
    patient_description: '',
    manufacturer: '',
    model: '',
    catalog_ref: '',
    components: '',
    body_location: '',
    implanted_on: '',
    match_type: 'none',
    recorded_status: 'UNVERIFIED',
    conditions: '',
    local_scanner: '',
    documentation: [] as Doc[],
    conflict: false,
    conflict_note: '',
};
type Form = typeof empty;

function toForm(i: Implant): Form {
    return {
        category: i.category,
        patient_description: i.patientDescription ?? '',
        manufacturer: i.manufacturer ?? '',
        model: i.model ?? '',
        catalog_ref: i.catalogRef ?? '',
        components: i.components ?? '',
        body_location: i.bodyLocation ?? '',
        implanted_on: i.implantedOn ?? '',
        match_type: i.matchType,
        recorded_status: i.recordedStatus,
        conditions: i.conditions ?? '',
        local_scanner: i.localScanner ?? '',
        documentation: i.documentation,
        conflict: i.conflict,
        conflict_note: i.conflictNote ?? '',
    };
}

function ImplantForm({ initial, onSubmit, onCancel, busy }: { initial: Form; onSubmit: (f: Form) => void; onCancel: () => void; busy: boolean }) {
    const t = useT();
    const { options } = usePage<Props>().props;
    const [f, setF] = useState<Form>(initial);
    const set = <K extends keyof Form>(k: K, v: Form[K]) => setF((x) => ({ ...x, [k]: v }));
    const id = (k: string) => `mri-${k}`;
    return (
        <form
            className="space-y-3"
            onSubmit={(e) => {
                e.preventDefault();
                onSubmit(f);
            }}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <div>
                    <FieldLabel htmlFor={id('category')}>{t('Category')}</FieldLabel>
                    <NativeSelect id={id('category')} value={f.category} onChange={(e) => set('category', e.target.value)}>
                        {options.categories.map((c) => (
                            <option key={c} value={c}>
                                {t(CATEGORY_LABELS[c] ?? c)}
                            </option>
                        ))}
                    </NativeSelect>
                </div>
                <div>
                    <FieldLabel htmlFor={id('loc')}>{t('Body location')}</FieldLabel>
                    <Input id={id('loc')} value={f.body_location} onChange={(e) => set('body_location', e.target.value)} />
                </div>
                <div>
                    <FieldLabel htmlFor={id('man')}>{t('Manufacturer')}</FieldLabel>
                    <Input id={id('man')} value={f.manufacturer} onChange={(e) => set('manufacturer', e.target.value)} />
                </div>
                <div>
                    <FieldLabel htmlFor={id('model')}>{t('Exact model')}</FieldLabel>
                    <Input id={id('model')} value={f.model} onChange={(e) => set('model', e.target.value)} />
                </div>
                <div>
                    <FieldLabel htmlFor={id('cat')}>{t('Catalog / reference number')}</FieldLabel>
                    <Input id={id('cat')} value={f.catalog_ref} onChange={(e) => set('catalog_ref', e.target.value)} />
                </div>
                <div>
                    <FieldLabel htmlFor={id('date')}>{t('Implanted on (as documented)')}</FieldLabel>
                    <Input id={id('date')} value={f.implanted_on} onChange={(e) => set('implanted_on', e.target.value)} />
                </div>
            </div>
            <div>
                <FieldLabel htmlFor={id('comp')}>{t('Associated components (leads, adapters, abandoned parts)')}</FieldLabel>
                <Textarea id={id('comp')} rows={2} value={f.components} onChange={(e) => set('components', e.target.value)} />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <div>
                    <FieldLabel htmlFor={id('match')}>{t('Match to documentation')}</FieldLabel>
                    <NativeSelect id={id('match')} value={f.match_type} onChange={(e) => set('match_type', e.target.value)}>
                        {options.matchTypes.map((m) => (
                            <option key={m} value={m}>
                                {t(MATCH_LABELS[m] ?? m)}
                            </option>
                        ))}
                    </NativeSelect>
                </div>
                <div>
                    <FieldLabel htmlFor={id('status')}>{t('MR status recorded from the documentation')}</FieldLabel>
                    <NativeSelect
                        id={id('status')}
                        value={f.recorded_status}
                        onChange={(e) => set('recorded_status', e.target.value)}
                        aria-describedby={id('status-h')}
                    >
                        {options.statuses.map((s) => (
                            <option key={s} value={s}>
                                {t(STATUS_LABELS[s] ?? s)}
                            </option>
                        ))}
                    </NativeSelect>
                    <p id={id('status-h')} className="text-muted-foreground mt-1 text-xs">
                        {t('Transcribe exactly what the labeling for this exact model says. RadCentria never assigns a status.')}
                    </p>
                </div>
            </div>
            {f.recorded_status === 'MR_CONDITIONAL' && (
                <div className="grid gap-3 sm:grid-cols-2">
                    <div>
                        <FieldLabel htmlFor={id('cond')}>{t('Labeled conditions (as written in the documentation)')}</FieldLabel>
                        <Textarea id={id('cond')} rows={3} value={f.conditions} onChange={(e) => set('conditions', e.target.value)} />
                    </div>
                    <div>
                        <FieldLabel htmlFor={id('scanner')}>{t('Local scanner checked against the conditions')}</FieldLabel>
                        <Textarea id={id('scanner')} rows={3} value={f.local_scanner} onChange={(e) => set('local_scanner', e.target.value)} />
                    </div>
                </div>
            )}
            <fieldset className="rounded-md border p-3">
                <legend className="px-1 text-sm font-medium">{t('Documentation and references')}</legend>
                {f.documentation.map((d, i) => (
                    <div key={i} className="mb-2 grid gap-2 sm:grid-cols-[1fr_1fr_10rem_9rem_auto]">
                        <Input
                            aria-label={t('Title')}
                            placeholder={t('Title')}
                            value={d.title}
                            onChange={(e) =>
                                set(
                                    'documentation',
                                    f.documentation.map((x, j) => (j === i ? { ...x, title: e.target.value } : x)),
                                )
                            }
                        />
                        <Input
                            aria-label={t('Link (optional)')}
                            placeholder="https://"
                            value={d.url ?? ''}
                            onChange={(e) =>
                                set(
                                    'documentation',
                                    f.documentation.map((x, j) => (j === i ? { ...x, url: e.target.value } : x)),
                                )
                            }
                        />
                        <NativeSelect
                            aria-label={t('Kind')}
                            value={d.kind}
                            onChange={(e) =>
                                set(
                                    'documentation',
                                    f.documentation.map((x, j) => (j === i ? { ...x, kind: e.target.value } : x)),
                                )
                            }
                        >
                            {options.docKinds.map((k) => (
                                <option key={k} value={k}>
                                    {t(DOC_LABELS[k] ?? k)}
                                </option>
                            ))}
                        </NativeSelect>
                        <Input
                            type="date"
                            aria-label={t('Consulted on')}
                            value={d.accessedOn ?? ''}
                            onChange={(e) =>
                                set(
                                    'documentation',
                                    f.documentation.map((x, j) => (j === i ? { ...x, accessedOn: e.target.value } : x)),
                                )
                            }
                        />
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                set(
                                    'documentation',
                                    f.documentation.filter((_, j) => j !== i),
                                )
                            }
                        >
                            {t('Remove')}
                        </Button>
                    </div>
                ))}
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() =>
                        set('documentation', [
                            ...f.documentation,
                            { title: '', url: '', kind: 'manufacturer_labeling', accessedOn: new Date().toISOString().slice(0, 10) },
                        ])
                    }
                >
                    <Plus className="size-4" aria-hidden /> {t('Add documentation')}
                </Button>
            </fieldset>
            <div className="flex items-start gap-2">
                <input
                    id={id('conflict')}
                    type="checkbox"
                    className="mt-1 size-5"
                    checked={f.conflict}
                    onChange={(e) => set('conflict', e.target.checked)}
                />
                <label htmlFor={id('conflict')} className="text-sm">
                    {t('Conflicting information (e.g. the card and the operative note disagree)')}
                </label>
            </div>
            {f.conflict && (
                <div>
                    <FieldLabel htmlFor={id('cnote')}>{t('Describe the conflict')}</FieldLabel>
                    <Textarea id={id('cnote')} rows={2} value={f.conflict_note} onChange={(e) => set('conflict_note', e.target.value)} />
                </div>
            )}
            <div className="flex flex-wrap gap-2">
                <Button type="submit" disabled={busy}>
                    {t('Save record')}
                </Button>
                <Button type="button" variant="outline" onClick={onCancel}>
                    {t('Cancel')}
                </Button>
            </div>
        </form>
    );
}

export default function MriSafety() {
    const t = useT();
    const p = usePage<Props>().props;
    const c = p.case;
    const [editing, setEditing] = useState<number | 'new' | null>(null);
    const [verifying, setVerifying] = useState<number | null>(null);
    const [note, setNote] = useState('');
    const [conditionsChecked, setConditionsChecked] = useState(false);
    const [refer, setRefer] = useState('');
    const [busy, setBusy] = useState(false);
    const post = (url: string, data: Record<string, unknown>) => {
        setBusy(true);
        router.post(url, { version: c.version, ...data } as never, {
            preserveScroll: true,
            onSuccess: () => {
                setEditing(null);
                setVerifying(null);
                setNote('');
            },
            onFinish: () => setBusy(false),
        });
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: c.reference, href: route('cases.show', c.id) },
                { title: t('MRI Safety Navigator'), href: route('mri.show', c.id) },
            ]}
        >
            <Head title={t('MRI Safety Navigator')} />
            <div className="grid gap-4 p-4 lg:grid-cols-[1fr_22rem] lg:p-6">
                <div className="space-y-4">
                    <div>
                        <h1 className="text-xl font-semibold">{t('MRI Safety Navigator')}</h1>
                        <p className="text-muted-foreground text-sm">
                            {c.patient} · {c.examName} · {c.stateLabel}
                        </p>
                        <p className="mt-2 rounded-md border border-amber-400 bg-amber-50 p-2 text-xs text-amber-950 dark:bg-amber-950 dark:text-amber-50">
                            {t(
                                'Manual, structured documentation. RadCentria does not look up any external database (no authorized integration exists) and never assigns an MR status or clears a patient. Rule set :id :version (DRAFT, not clinically reviewed).',
                                { id: p.screening.ruleset.id, version: p.screening.ruleset.version },
                            )}
                        </p>
                    </div>

                    <Panel title={t('What the patient reported')} id="mri-patient-h">
                        <dl className="grid gap-1 text-sm sm:grid-cols-[14rem_1fr]">
                            <dt className="text-muted-foreground">{t('Implant, device or metal in the body')}</dt>
                            <dd>
                                {p.patientReport.implant
                                    ? t(p.patientReport.implant === 'yes' ? 'Yes' : p.patientReport.implant === 'no' ? 'No' : 'Unknown')
                                    : t('Not answered')}
                            </dd>
                            <dt className="text-muted-foreground">{t('What the patient knows about the implant')}</dt>
                            <dd>{p.patientReport.description ?? '—'}</dd>
                            <dt className="text-muted-foreground">{t('Possible metal fragments (injury or metalwork)')}</dt>
                            <dd>
                                {p.patientReport.metal
                                    ? t(p.patientReport.metal === 'yes' ? 'Yes' : p.patientReport.metal === 'no' ? 'No' : 'Unknown')
                                    : t('Not answered')}
                            </dd>
                        </dl>
                        <p className="text-muted-foreground mt-2 text-xs">{t("The patient's words are never a classification.")}</p>
                    </Panel>

                    <section aria-labelledby="mri-blockers-h" className="rounded-xl border-2 border-amber-500 p-4">
                        <h2 id="mri-blockers-h" className="flex items-center gap-1.5 text-base font-semibold">
                            <AlertTriangle className="size-5" aria-hidden /> {t('Open safety items (rules engine)')}
                        </h2>
                        {p.blockers.length ? (
                            <ul className="mt-2 ml-5 list-disc space-y-1 text-sm">
                                {p.blockers.map((b, i) => (
                                    <li key={i}>{b}</li>
                                ))}
                            </ul>
                        ) : (
                            <p className="mt-2 text-sm">{t('No open item reported by the rules engine.')}</p>
                        )}
                    </section>

                    <section aria-labelledby="mri-implants-h" className="space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 id="mri-implants-h" className="text-base font-semibold">
                                {t('Implants and devices')} <span className="text-muted-foreground font-normal">({p.implants.length})</span>
                            </h2>
                            {p.canEdit && editing === null && (
                                <Button size="sm" onClick={() => setEditing('new')}>
                                    <Plus className="size-4" aria-hidden /> {t('Record an implant or device')}
                                </Button>
                            )}
                        </div>
                        {editing === 'new' && (
                            <Panel title={t('New implant or device record')} id="mri-new-h">
                                <ImplantForm
                                    initial={{ ...empty, patient_description: p.patientReport.description ?? '' }}
                                    busy={busy}
                                    onCancel={() => setEditing(null)}
                                    onSubmit={(f) => post(route('mri.store', c.id), f)}
                                />
                            </Panel>
                        )}
                        {p.implants.length === 0 && editing !== 'new' && (
                            <p className="text-muted-foreground text-sm">{t('No implant or device recorded yet.')}</p>
                        )}
                        {p.implants.map((i) => (
                            <article key={i.id} className="bg-card rounded-xl border p-4" aria-labelledby={`imp-${i.id}`}>
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <h3 id={`imp-${i.id}`} className="font-semibold">
                                            #{i.recordNo} ·{' '}
                                            {[i.manufacturer, i.model].filter(Boolean).join(' ') || i.patientDescription || t('Unidentified implant')}
                                        </h3>
                                        <p className="text-muted-foreground text-xs">
                                            {t(CATEGORY_LABELS[i.category] ?? i.category)} · {t('Revision :n', { n: i.revision })} ·{' '}
                                            {t('by :name', { name: i.author ?? '—' })} · {formatDateTime(i.updatedAt)}
                                        </p>
                                    </div>
                                    <VerificationChip i={i} />
                                </div>
                                <dl className="mt-2 grid gap-1 text-sm sm:grid-cols-[13rem_1fr]">
                                    <dt className="text-muted-foreground">{t('MR status recorded from the documentation')}</dt>
                                    <dd className="font-medium">{t(STATUS_LABELS[i.recordedStatus] ?? i.recordedStatus)}</dd>
                                    <dt className="text-muted-foreground">{t('Match to documentation')}</dt>
                                    <dd>{t(MATCH_LABELS[i.matchType] ?? i.matchType)}</dd>
                                    {i.catalogRef && (
                                        <>
                                            <dt className="text-muted-foreground">{t('Catalog / reference number')}</dt>
                                            <dd>{i.catalogRef}</dd>
                                        </>
                                    )}
                                    {i.conditions && (
                                        <>
                                            <dt className="text-muted-foreground">{t('Labeled conditions')}</dt>
                                            <dd className="whitespace-pre-line">{i.conditions}</dd>
                                        </>
                                    )}
                                    {i.localScanner && (
                                        <>
                                            <dt className="text-muted-foreground">{t('Local scanner')}</dt>
                                            <dd>{i.localScanner}</dd>
                                        </>
                                    )}
                                    {i.conflict && (
                                        <>
                                            <dt className="text-muted-foreground">{t('Conflict')}</dt>
                                            <dd>{i.conflictNote ?? '—'}</dd>
                                        </>
                                    )}
                                </dl>
                                {i.documentation.length > 0 && (
                                    <ul className="mt-2 space-y-1 text-sm">
                                        {i.documentation.map((d, j) => (
                                            <li key={j} className="flex items-start gap-1.5">
                                                <FileText className="mt-0.5 size-4 shrink-0" aria-hidden />
                                                <span>
                                                    {d.url ? (
                                                        <a href={d.url} target="_blank" rel="noopener noreferrer" className="underline">
                                                            {d.title}
                                                        </a>
                                                    ) : (
                                                        d.title
                                                    )}{' '}
                                                    <span className="text-muted-foreground text-xs">
                                                        · {t(DOC_LABELS[d.kind] ?? d.kind)}{' '}
                                                        {d.accessedOn && `· ${t('consulted :date', { date: d.accessedOn })}`}
                                                    </span>
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {i.verification !== 'VERIFIED' && i.missing.length > 0 && (
                                    <div className="mt-2 rounded-md bg-amber-50 p-2 text-xs text-amber-950 dark:bg-amber-950 dark:text-amber-50">
                                        <p className="flex items-center gap-1 font-semibold">
                                            <CircleHelp className="size-3.5" aria-hidden /> {t('Still missing before verification:')}
                                        </p>
                                        <ul className="mt-0.5 ml-4 list-disc">
                                            {i.missing.map((m) => (
                                                <li key={m}>{m}</li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                                {i.verification === 'VERIFIED' && i.verificationNote && (
                                    <p className="mt-2 text-xs">
                                        {t('Verification note:')} {i.verificationNote} · {formatDateTime(i.verifiedAt)}
                                    </p>
                                )}
                                {editing === i.id ? (
                                    <div className="mt-3 border-t pt-3">
                                        <ImplantForm
                                            initial={toForm(i)}
                                            busy={busy}
                                            onCancel={() => setEditing(null)}
                                            onSubmit={(f) => post(route('mri.revise', [c.id, i.id]), f)}
                                        />
                                    </div>
                                ) : (
                                    <div className="mt-3 flex flex-wrap gap-2">
                                        {p.canEdit && (
                                            <Button size="sm" variant="outline" onClick={() => setEditing(i.id)}>
                                                {t('Edit (new revision)')}
                                            </Button>
                                        )}
                                        {p.canVerify && i.verification !== 'VERIFIED' && (
                                            <Button size="sm" variant="outline" disabled={i.missing.length > 0} onClick={() => setVerifying(i.id)}>
                                                <CheckCircle2 className="size-4" aria-hidden /> {t('Verify as MR safety reviewer')}
                                            </Button>
                                        )}
                                    </div>
                                )}
                                {verifying === i.id && (
                                    <form
                                        className="mt-3 space-y-2 border-t pt-3"
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            post(route('mri.verify', [c.id, i.id]), { note, conditions_checked: conditionsChecked });
                                        }}
                                    >
                                        <FieldLabel htmlFor={`vnote-${i.id}`}>
                                            {t('Verification note (what you checked; recorded with your name)')}
                                        </FieldLabel>
                                        <Textarea id={`vnote-${i.id}`} rows={2} required value={note} onChange={(e) => setNote(e.target.value)} />
                                        {i.recordedStatus === 'MR_CONDITIONAL' && (
                                            <label className="flex items-start gap-2 text-sm">
                                                <input
                                                    type="checkbox"
                                                    className="mt-0.5 size-5"
                                                    checked={conditionsChecked}
                                                    onChange={(e) => setConditionsChecked(e.target.checked)}
                                                />
                                                <span>{t('I checked each labeled condition against the local scanner and they can be met')}</span>
                                            </label>
                                        )}
                                        <Button type="submit" size="sm" disabled={busy || !note.trim()}>
                                            {t('Record verification')}
                                        </Button>
                                    </form>
                                )}
                            </article>
                        ))}
                        {p.history.length > 0 && (
                            <details className="text-sm">
                                <summary className="flex cursor-pointer items-center gap-1 font-medium">
                                    <History className="size-4" aria-hidden /> {t('Earlier revisions (:n)', { n: p.history.length })}
                                </summary>
                                <ul className="mt-2 space-y-1">
                                    {p.history.map((h) => (
                                        <li key={h.id} className="text-muted-foreground text-xs">
                                            #{h.recordNo} r{h.revision} · {h.status} · {[h.manufacturer, h.model].filter(Boolean).join(' ') || '—'} ·{' '}
                                            {h.verification} · {formatDateTime(h.updatedAt)}
                                        </li>
                                    ))}
                                </ul>
                            </details>
                        )}
                    </section>

                    {p.referAction && (
                        <Panel title={t('Refer to the MR safety team')} id="mri-refer-h">
                            {p.referAction.blockedReason ? (
                                <p className="text-sm">{p.referAction.blockedReason}</p>
                            ) : (
                                <form
                                    className="space-y-2"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        setBusy(true);
                                        router.post(
                                            route('cases.action', [c.id, 'refer_mr_safety']),
                                            { version: c.version, reason: refer },
                                            { onFinish: () => setBusy(false) },
                                        );
                                    }}
                                >
                                    <FieldLabel htmlFor="refer-reason">{t('What the MR safety team should review (required)')}</FieldLabel>
                                    <Textarea id="refer-reason" rows={3} required value={refer} onChange={(e) => setRefer(e.target.value)} />
                                    <Button type="submit" disabled={busy || !refer.trim()}>
                                        <Send className="size-4" aria-hidden /> {t('Refer to the MR safety team')}
                                    </Button>
                                </form>
                            )}
                        </Panel>
                    )}
                    <p>
                        <Link href={route('cases.show', c.id)} className="text-brand-teal text-sm underline">
                            {t('Back to the case (Marie is available there)')}
                        </Link>
                    </p>
                </div>

                <aside aria-labelledby="mri-sources-h" className="space-y-3">
                    <h2 id="mri-sources-h" className="text-base font-semibold">
                        {t('Reference sources (open externally)')}
                    </h2>
                    <p className="text-muted-foreground text-xs">
                        {t(
                            'Links open the official or specialized website in a new tab. Consult the current labeling for the exact make and model; record what you verified here.',
                        )}
                    </p>
                    <ul className="space-y-3">
                        {p.sources.map((s) => (
                            <li key={s.id} className="bg-card rounded-lg border p-3 text-sm">
                                <a
                                    href={s.url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-start gap-1 font-medium underline"
                                >
                                    <ExternalLink className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                                    <span lang="en">{s.title}</span>
                                    <span className="sr-only"> {t('(opens in a new tab)')}</span>
                                </a>
                                <p className="text-muted-foreground mt-0.5 text-xs" lang="en">
                                    {s.organization} · {s.versionLabel}
                                </p>
                                <p className="mt-1 text-xs" lang="en">
                                    {s.summary}
                                </p>
                                {s.usageRestrictions && (
                                    <p className="text-muted-foreground mt-1 text-xs" lang="en">
                                        {s.usageRestrictions}
                                    </p>
                                )}
                                <p className="text-muted-foreground mt-1 text-[11px]">
                                    {t('Original language: English')} ·{' '}
                                    {s.status === 'REVIEWED' ? t('reviewed') : t('DRAFT — not clinically reviewed')}
                                </p>
                            </li>
                        ))}
                        <li className="text-xs">
                            <a
                                href="https://www.mrisafety.com/Disclaimer.html"
                                target="_blank"
                                rel="noopener noreferrer"
                                className="underline"
                                lang="en"
                            >
                                MRIsafety.com — Disclaimer
                            </a>
                        </li>
                    </ul>
                </aside>
            </div>
        </AppLayout>
    );
}
