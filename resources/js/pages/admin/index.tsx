import { NativeSelect, Panel } from '@/components/rc/fields';
import { DraftBadge, formatDateTime } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, useForm, usePage } from '@inertiajs/react';
import { BookOpen, Building2, ClipboardList, FileClock, ShieldCheck, Workflow } from 'lucide-react';
import * as React from 'react';
import { useRef, useState } from 'react';

import { t } from '@/lib/i18n';
interface Props {
    institution: { name: string; preset: string; presetLabel: string };
    scope: 'sandbox' | 'institution';
    readOnly: boolean;
    policy: {
        nursing_verification_required: boolean;
        consent_required?: boolean;
        urgent_resolution?: string;
        protocol_assignment_actor: string;
        physician_review_trigger: string;
        review_flags: string[];
        unknown_outcomes: Record<string, string>;
        lab_max_age_days: number;
        passport_ttl_hours: number;
    };
    defaults: Props['policy'];
    reviewFlagOptions: string[];
    unknownRules: { id: string; message: string }[];
    unknownOutcomeOptions: string[];
    audit: {
        id: number;
        label: string;
        type: string;
        actor: string;
        role: string | null;
        caseId: number | null;
        fields: string[];
        from: string | null;
        to: string | null;
        version: number | null;
        at: string;
    }[];
    protocols: { id: number; code: string; name: string; status: string; standing_eligible: boolean }[];
    evidence: { id: string; title: string; status: string; urlStatus: string }[];
    ruleset: { id: string; version: string; status: string; title: string };
    demoMode: boolean;
    [key: string]: unknown;
}

/** One category visible at a time; Workflow first. English keys, translated where rendered. */
const CATEGORIES = [
    { key: 'workflow', label: 'Workflow', icon: Workflow },
    { key: 'protocols', label: 'Protocols', icon: ClipboardList },
    { key: 'institution', label: 'Institution', icon: Building2 },
    { key: 'safety', label: 'Safety', icon: ShieldCheck },
    { key: 'guidance', label: 'Guidance', icon: BookOpen },
    { key: 'audit', label: 'Audit', icon: FileClock },
] as const;
type Category = (typeof CATEGORIES)[number]['key'];

export default function AdminIndex() {
    const p = usePage<Props>().props;
    const form = useForm({
        nursing_verification_required: p.policy.nursing_verification_required,
        consent_required: !!p.policy.consent_required,
        urgent_resolution: p.policy.urgent_resolution ?? 'nurse_or_radiologist',
        protocol_assignment_actor: p.policy.protocol_assignment_actor,
        physician_review_trigger: p.policy.physician_review_trigger,
        review_flags: p.policy.review_flags,
        unknown_outcomes: p.policy.unknown_outcomes ?? {},
    });
    const [tab, setTab] = useState<Category>('workflow');
    const tabRefs = useRef<(HTMLButtonElement | null)[]>([]);

    // Tablist keyboard pattern (WAI-ARIA APG): one tab stop, arrows move and select, Home/End jump.
    const onTabKey = (e: React.KeyboardEvent, i: number) => {
        const last = CATEGORIES.length - 1;
        const next = { ArrowRight: i + 1, ArrowDown: i + 1, ArrowLeft: i - 1, ArrowUp: i - 1, Home: 0, End: last }[e.key];
        if (next === undefined) return;
        e.preventDefault();
        const n = (next + CATEGORIES.length) % CATEGORIES.length;
        setTab(CATEGORIES[n].key);
        tabRefs.current[n]?.focus();
    };

    // Every settings category edits the same policy; any of their Save buttons sends all fields in one request.
    const save = (e: React.FormEvent) => {
        e.preventDefault();
        if (!p.readOnly) form.put(route('admin.settings'), { preserveScroll: true, onSuccess: () => form.setDefaults() });
    };
    const saveBar = (
        <div className="flex flex-wrap items-center gap-3 border-t pt-4">
            <Button type="submit" disabled={form.processing || p.readOnly}>
                {t('Save settings')}
            </Button>
            {form.isDirty && !p.readOnly && <span className="text-muted-foreground text-xs">{t('Unsaved changes')}</span>}
        </div>
    );
    const checkboxRow = (field: 'consent_required' | 'nursing_verification_required', label: string, hint: string) => (
        <label className="flex items-start gap-2 text-sm">
            <input type="checkbox" className="mt-1" checked={form.data[field]} onChange={(e) => form.setData(field, e.target.checked)} />
            <span>
                <span className="font-medium">{label}</span>
                <span className="text-muted-foreground block text-xs">{hint}</span>
            </span>
        </label>
    );

    const panels: Record<Category, React.ReactNode> = {
        workflow: (
            <Panel title={t('Workflow toggles')} id="toggles-h">
                <form className="space-y-4" onSubmit={save}>
                    <fieldset disabled={p.readOnly} className="space-y-4 disabled:opacity-70">
                        {checkboxRow(
                            'consent_required',
                            t('Documented consent required before acquisition'),
                            t('Staff record the decision (given, refused, withdrawn). Reading educational material is not consent.'),
                        )}
                        {checkboxRow(
                            'nursing_verification_required',
                            t('Nursing verification required'),
                            t('When off, submitted pre-screening goes straight to protocol review.'),
                        )}
                        <div className="max-w-md">
                            <label htmlFor="trigger" className="text-sm font-medium">
                                {t('Physician review trigger')}
                            </label>
                            <NativeSelect
                                id="trigger"
                                value={form.data.physician_review_trigger}
                                onChange={(e) => form.setData('physician_review_trigger', e.target.value)}
                            >
                                <option value="any_flag">{t('Any clinician-review flag')}</option>
                                <option value="specific_flags">{t('Only specific flags')}</option>
                            </NativeSelect>
                        </div>
                        {form.data.physician_review_trigger === 'specific_flags' && (
                            <fieldset className="space-y-1">
                                <legend className="text-sm font-medium">{t('Flags that require a radiologist')}</legend>
                                {p.reviewFlagOptions.map((f) => (
                                    <label key={f} className="flex items-center gap-2 font-mono text-xs">
                                        <input
                                            type="checkbox"
                                            checked={form.data.review_flags.includes(f)}
                                            onChange={(e) =>
                                                form.setData(
                                                    'review_flags',
                                                    e.target.checked ? [...form.data.review_flags, f] : form.data.review_flags.filter((x) => x !== f),
                                                )
                                            }
                                        />
                                        {f}
                                    </label>
                                ))}
                            </fieldset>
                        )}
                    </fieldset>
                    {saveBar}
                </form>
            </Panel>
        ),
        protocols: (
            <Panel title={t('Protocols')} id="protocols-h">
                <form className="space-y-4" onSubmit={save}>
                    <fieldset disabled={p.readOnly} className="max-w-md disabled:opacity-70">
                        <label htmlFor="actor" className="text-sm font-medium">
                            {t('Who assigns the protocol')}
                        </label>
                        <NativeSelect
                            id="actor"
                            value={form.data.protocol_assignment_actor}
                            onChange={(e) => form.setData('protocol_assignment_actor', e.target.value)}
                        >
                            <option value="technologist">{t('Technologist — standing protocol (Brazil-style)')}</option>
                            <option value="radiologist">{t('Radiologist — physician-first (US-style)')}</option>
                        </NativeSelect>
                    </fieldset>
                    {saveBar}
                </form>
                <h3 className="mt-6 text-xs font-medium">{t('Protocol catalog')}</h3>
                <ul className="mt-1 divide-y text-xs">
                    {p.protocols.map((pr) => (
                        <li key={pr.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                            <span>
                                <span className="font-mono">{pr.code}</span> — {pr.name}
                            </span>
                            <span className="text-muted-foreground">{pr.status}</span>
                        </li>
                    ))}
                </ul>
            </Panel>
        ),
        institution: (
            <Panel title={t('Institution')} id="institution-h">
                <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[auto_1fr]">
                    <dt className="text-muted-foreground">{t('Name')}</dt>
                    <dd>{p.institution.name}</dd>
                    <dt className="text-muted-foreground">{t('Workflow preset')}</dt>
                    <dd>{p.institution.presetLabel}</dd>
                </dl>
                <p className="text-muted-foreground mt-4 text-xs">
                    {t('Site placeholders (demo values, to be set by the site): lab recency :days days · passport validity :hours h.', {
                        days: p.policy.lab_max_age_days,
                        hours: p.policy.passport_ttl_hours,
                    })}
                </p>
                {p.demoMode && (
                    <p className="text-muted-foreground mt-2 text-xs">
                        {t(
                            "Demo data can only be restored by an operator over SSH (:command). There is no reset button: it would erase every visitor's sandbox.",
                            { command: 'php artisan demo:reset' },
                        )}
                    </p>
                )}
            </Panel>
        ),
        safety: (
            <Panel title={t('Safety')} id="safety-h">
                <form className="space-y-4" onSubmit={save}>
                    <p className="flex items-start gap-1.5 rounded-md bg-teal-50 p-2 text-xs text-teal-900 dark:bg-teal-950 dark:text-teal-100">
                        <ShieldCheck className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                        {t(
                            'Safety gates cannot be disabled: missing data is never assumed negative, urgent and out-of-scope cases always stop the routine path, and a clinician decision becomes stale when new safety information arrives.',
                        )}
                    </p>
                    <fieldset disabled={p.readOnly} className="space-y-4 disabled:opacity-70">
                        <label className="block text-sm">
                            <span className="font-medium">{t('Who may resolve an urgent alert')}</span>
                            <select
                                className="border-input bg-background mt-1 block h-10 w-full max-w-md rounded-md border px-2 text-sm disabled:opacity-50"
                                value={form.data.urgent_resolution}
                                onChange={(e) => form.setData('urgent_resolution', e.target.value)}
                            >
                                <option value="nurse_or_radiologist">{t('Nurse or radiologist, after a documented assessment')}</option>
                                <option value="radiologist">{t('Physician (radiologist) only; nursing assesses and requests review')}</option>
                            </select>
                            <span className="text-muted-foreground block text-xs">
                                {t('An urgent alert always blocks routine steps until it is resolved; this only chooses who resolves it.')}
                            </span>
                        </label>
                        <fieldset className="space-y-2">
                            <legend className="text-sm font-medium">{t('When a safety answer is “unknown”')}</legend>
                            <p className="text-muted-foreground text-xs">
                                {t(
                                    'Unknown is never treated as negative. Choose whether nursing must obtain the information, or a radiologist must review it.',
                                )}
                            </p>
                            {p.unknownRules.map((r) => (
                                <div key={r.id} className="max-w-md">
                                    <label htmlFor={`unk-${r.id}`} className="font-mono text-xs">
                                        {r.id}
                                    </label>
                                    <NativeSelect
                                        id={`unk-${r.id}`}
                                        value={form.data.unknown_outcomes[r.id] ?? 'INFORMATION_REQUIRED'}
                                        onChange={(e) => form.setData('unknown_outcomes', { ...form.data.unknown_outcomes, [r.id]: e.target.value })}
                                    >
                                        {p.unknownOutcomeOptions.map((o) => (
                                            <option key={o} value={o}>
                                                {o === 'INFORMATION_REQUIRED'
                                                    ? t('Information required (blocks until supplied)')
                                                    : t('Clinician review required (radiologist decides)')}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                </div>
                            ))}
                        </fieldset>
                    </fieldset>
                    {saveBar}
                </form>
            </Panel>
        ),
        guidance: (
            <Panel title={t('Clinical content status')} id="content-h">
                <p className="flex flex-wrap items-center gap-2 text-sm">
                    {p.ruleset.title} ({p.ruleset.id} {p.ruleset.version}) {p.ruleset.status !== 'APPROVED' && <DraftBadge />}
                </p>
                <ul className="mt-3 divide-y text-xs">
                    {p.evidence.map((e) => (
                        <li key={e.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                            <span>{e.title}</span>
                            <span className={e.status === 'REVIEWED' ? 'text-teal-700 dark:text-teal-300' : 'text-amber-700 dark:text-amber-300'}>
                                {e.status} · link {e.urlStatus}
                            </span>
                        </li>
                    ))}
                </ul>
            </Panel>
        ),
        audit: (
            <Panel
                title={t('Audit log (latest 100)')}
                id="audit-h"
                actions={<span className="text-muted-foreground text-xs">{t('Event metadata and field names only — no medical payload')}</span>}
            >
                <div className="overflow-x-auto">
                    <table className="w-full text-xs">
                        <thead className="text-muted-foreground text-left">
                            <tr>
                                <th className="py-1 pr-3">{t('When')}</th>
                                <th className="py-1 pr-3">{t('Event')}</th>
                                <th className="py-1 pr-3">{t('Actor')}</th>
                                <th className="py-1 pr-3">{t('Case')}</th>
                                <th className="py-1 pr-3">{t('Fields / transition')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {p.audit.map((a) => (
                                <tr key={a.id}>
                                    <td className="py-1 pr-3 whitespace-nowrap">{formatDateTime(a.at)}</td>
                                    <td className="py-1 pr-3">{a.label}</td>
                                    <td className="py-1 pr-3">
                                        {a.actor} {a.role && <span className="text-muted-foreground">({a.role})</span>}
                                    </td>
                                    <td className="py-1 pr-3">{a.caseId ? `#${a.caseId}${a.version ? ` v${a.version}` : ''}` : '—'}</td>
                                    <td className="py-1 pr-3">{a.from || a.to ? `${a.from ?? ''} → ${a.to ?? ''}` : a.fields.join(', ')}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Panel>
        ),
    };

    return (
        <AppLayout breadcrumbs={[{ title: t('Institution settings & audit'), href: '/admin' }]}>
            <Head title={t('Admin')} />
            <div className="space-y-4 p-4 lg:p-6">
                <div>
                    <h1 className="text-xl font-semibold">{p.institution.name}</h1>
                    <p className="text-muted-foreground text-sm">
                        {t('Preset: :preset. Admins configure workflow for their own institution only and have no access to clinical records.', {
                            preset: p.institution.presetLabel,
                        })}
                    </p>
                </div>

                {p.scope === 'sandbox' && (
                    <p
                        role="note"
                        className="rounded-md border border-teal-300 bg-teal-50 px-3 py-1.5 text-xs text-teal-900 dark:bg-teal-950 dark:text-teal-100"
                    >
                        {t(
                            'Your sandbox: these toggles apply only to your private sandbox team and case. Other visitors and the shared demo are not affected.',
                        )}
                    </p>
                )}
                {p.readOnly && (
                    <p
                        role="note"
                        className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100"
                    >
                        {t(
                            "Read-only on the public demo: this shared admin's settings would change the workflow for every visitor. Start a fresh sandbox case from the home page to try the toggles with your own private admin.",
                        )}
                    </p>
                )}

                <div className="grid gap-4 lg:grid-cols-[13rem_minmax(0,1fr)]">
                    <div
                        role="tablist"
                        aria-label={t('Settings categories')}
                        className="flex flex-wrap gap-1 border-b lg:flex-col lg:flex-nowrap lg:self-start lg:border-b-0"
                    >
                        {CATEGORIES.map((c, i) => {
                            const selected = tab === c.key;
                            const Icon = c.icon;
                            return (
                                <button
                                    key={c.key}
                                    ref={(el) => {
                                        tabRefs.current[i] = el;
                                    }}
                                    type="button"
                                    role="tab"
                                    id={`admin-tab-${c.key}`}
                                    aria-selected={selected}
                                    aria-controls={`admin-panel-${c.key}`}
                                    tabIndex={selected ? 0 : -1}
                                    onClick={() => setTab(c.key)}
                                    onKeyDown={(e) => onTabKey(e, i)}
                                    className={`focus-visible:ring-ring -mb-px inline-flex items-center gap-2 border-b-2 px-3 py-2 text-sm font-medium focus-visible:ring-2 focus-visible:outline-none lg:mb-0 lg:rounded-md lg:border-b-0 lg:text-left ${
                                        selected
                                            ? 'border-brand-teal text-foreground lg:bg-muted'
                                            : 'text-muted-foreground hover:text-foreground lg:hover:bg-muted/50 border-transparent'
                                    }`}
                                >
                                    <Icon className="size-4 shrink-0" aria-hidden />
                                    {t(c.label)}
                                </button>
                            );
                        })}
                    </div>
                    {CATEGORIES.map((c) => (
                        <div
                            key={c.key}
                            role="tabpanel"
                            id={`admin-panel-${c.key}`}
                            aria-labelledby={`admin-tab-${c.key}`}
                            hidden={tab !== c.key}
                            tabIndex={0}
                            className="focus-visible:ring-ring min-w-0 rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                        >
                            {tab === c.key && panels[c.key]}
                        </div>
                    ))}
                </div>
            </div>
        </AppLayout>
    );
}
