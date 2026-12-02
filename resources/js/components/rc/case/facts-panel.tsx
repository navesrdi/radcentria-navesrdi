import { FieldLabel, NativeSelect, Panel, Textarea, TriChoice } from '@/components/rc/fields';
import { ProvenanceChip, formatDate, formatDateTime, formatValue } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { type Egfr, type FactItem } from '@/types/case';
import { router } from '@inertiajs/react';
import { Check, ChevronDown, History, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';

import { t } from '@/lib/i18n';
function submitFacts(caseId: number, version: number, items: Record<string, unknown>[], onDone: () => void) {
    router.post(route('cases.facts', caseId), { version, items } as never, { preserveScroll: true, onFinish: onDone });
}

function FactRow({ item, caseId, version, canEdit }: { item: FactItem; caseId: number; version: number; canEdit: boolean }) {
    const [mode, setMode] = useState<'view' | 'correct'>('view');
    const [showHistory, setShowHistory] = useState(false);
    const [value, setValue] = useState<string>(item.current?.value ?? '');
    const [note, setNote] = useState('');
    // Lab corrections keep the original entry unit and collection date unless the user changes them;
    // a new measurement starts with no date, so the collection date is always entered explicitly.
    const [unit, setUnit] = useState(item.current?.enteredUnit ?? item.current?.unit ?? 'mg/dL');
    const [observedOn, setObservedOn] = useState(item.current?.observedOn ?? '');
    const [busy, setBusy] = useState(false);
    const cur = item.current;
    const needsValidation = cur?.source === 'patient_reported' && item.safety;

    const confirm = () => {
        if (!cur) return;
        setBusy(true);
        submitFacts(caseId, version, [{ key: item.key, value: cur.value, supersedes_id: cur.id, note: t('Confirmed with patient') }], () =>
            setBusy(false),
        );
    };
    const save = () => {
        setBusy(true);
        const payload: Record<string, unknown> = { key: item.key, value, note: note || undefined };
        if (cur) payload.supersedes_id = cur.id;
        if (item.type === 'lab') Object.assign(payload, { unit, observed_on: observedOn || undefined });
        submitFacts(caseId, version, [payload], () => {
            setBusy(false);
            setMode('view');
            setNote('');
        });
    };

    return (
        <li className="py-2.5">
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="text-sm font-medium">
                        {item.label}
                        {item.required && !cur && <span className="ml-1 text-xs font-semibold text-amber-700">· {t('not answered')}</span>}
                    </p>
                    <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-sm">
                        <span
                            className={
                                cur?.value === 'unknown'
                                    ? 'font-semibold text-amber-800 dark:text-amber-300'
                                    : cur
                                      ? 'font-semibold'
                                      : 'text-muted-foreground'
                            }
                        >
                            {formatValue(cur?.value ?? null, cur?.unit)}
                        </span>
                        {cur?.observedOn && <span className="text-muted-foreground text-xs">(collected {formatDate(cur.observedOn)})</span>}
                        {cur?.enteredUnit && cur.enteredUnit !== cur.unit && (
                            <span className="text-muted-foreground text-xs">
                                · {t('entered as')} {cur.enteredValue} {cur.enteredUnit}
                            </span>
                        )}
                        {cur && <ProvenanceChip source={cur.source} />}
                        {needsValidation && <span className="text-[11px] font-semibold text-amber-700">{t('needs validation')}</span>}
                    </div>
                    {cur && (
                        <p className="text-muted-foreground mt-0.5 text-xs">
                            {cur.author ? `${cur.author.name} (${cur.author.role})` : (cur.sourceDetail ?? t('System'))}
                            {cur.source === 'imported' && cur.author && cur.sourceDetail ? ` · Imported · ${cur.sourceDetail}` : ''} ·{' '}
                            {formatDateTime(cur.createdAt)}
                            {cur.note ? ` · “${cur.note}”` : ''}
                        </p>
                    )}
                </div>
                <div className="flex shrink-0 items-center gap-1">
                    {item.history.length > 1 && (
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setShowHistory((s) => !s)}
                            aria-expanded={showHistory}
                            aria-label={t('History for :item', { item: item.label })}
                        >
                            <History className="size-4" />
                        </Button>
                    )}
                    {canEdit && item.key === 'urgent_symptoms' && (
                        <span className="text-muted-foreground max-w-40 text-right text-xs">{t('Managed in the urgent alert panel')}</span>
                    )}
                    {canEdit && needsValidation && item.key !== 'urgent_symptoms' && (
                        <Button size="sm" variant="outline" onClick={confirm} disabled={busy}>
                            <Check className="size-3.5" /> {t('Confirm')}
                        </Button>
                    )}
                    {canEdit && mode === 'view' && item.key !== 'urgent_symptoms' && (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setMode('correct')}
                            aria-label={cur ? t('Correct :item', { item: item.label }) : t('Add :item', { item: item.label })}
                        >
                            {cur ? <Pencil className="size-3.5" /> : <Plus className="size-3.5" />}
                        </Button>
                    )}
                </div>
            </div>

            {showHistory && (
                <ol className="mt-2 space-y-1 border-l-2 pl-3 text-xs" aria-label={`Version history for ${item.label}`}>
                    {item.history.map((h) => (
                        <li key={h.id} className={h.id === cur?.id ? 'font-medium' : 'text-muted-foreground'}>
                            {formatValue(h.value, h.unit)}
                            {h.observedOn ? ` · collected ${formatDate(h.observedOn)}` : ''}
                            {h.enteredUnit && h.enteredUnit !== h.unit ? ` · entered as ${h.enteredValue} ${h.enteredUnit}` : ''} ·{' '}
                            <ProvenanceChip source={h.source} /> · {h.author?.name ?? h.sourceDetail ?? t('System')} · v{h.caseVersion}
                            {h.note ? ` · “${h.note}”` : ''}
                            {h.id !== cur?.id && ' (preserved, superseded)'}
                        </li>
                    ))}
                </ol>
            )}

            {mode === 'correct' && (
                <div className="bg-muted/40 mt-2 space-y-2 rounded-lg border p-3">
                    {item.type === 'tri' && (
                        <TriChoice
                            name={item.label}
                            value={value || null}
                            onChange={setValue}
                            labels={{ yes: t('Yes'), no: t('No'), unknown: t('Unknown') }}
                        />
                    )}
                    {item.type === 'choice' && (
                        <NativeSelect value={value} onChange={(e) => setValue(e.target.value)} aria-label={item.label}>
                            <option value="">{t('Select…')}</option>
                            {item.options?.map((o) => (
                                <option key={o} value={o}>
                                    {o}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                    {item.type === 'text' && <Textarea value={value} onChange={(e) => setValue(e.target.value)} aria-label={item.label} rows={2} />}
                    {item.type === 'lab' && (
                        <div className="grid grid-cols-3 gap-2">
                            <div>
                                <FieldLabel htmlFor={`v-${item.key}`}>{t('Value')}</FieldLabel>
                                <Input id={`v-${item.key}`} inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} />
                            </div>
                            <div>
                                <FieldLabel htmlFor={`u-${item.key}`}>{t('Unit')}</FieldLabel>
                                <NativeSelect id={`u-${item.key}`} value={unit} onChange={(e) => setUnit(e.target.value)}>
                                    <option value="mg/dL">{t('mg/dL')}</option>
                                    <option value="umol/L">{t('µmol/L')}</option>
                                </NativeSelect>
                            </div>
                            <div>
                                <FieldLabel htmlFor={`d-${item.key}`} hint={t('required')}>
                                    {t('Collection date')}
                                </FieldLabel>
                                <Input
                                    id={`d-${item.key}`}
                                    type="date"
                                    value={observedOn}
                                    max={new Date().toISOString().slice(0, 10)}
                                    onChange={(e) => setObservedOn(e.target.value)}
                                />
                            </div>
                        </div>
                    )}
                    <div>
                        <FieldLabel htmlFor={`n-${item.key}`} hint={t('source / reason (original stays on record)')}>
                            {t('Note')}
                        </FieldLabel>
                        <Input
                            id={`n-${item.key}`}
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            placeholder={t('e.g. Confirmed with patient; outside lab report')}
                        />
                    </div>
                    <div className="flex gap-2">
                        <Button size="sm" onClick={save} disabled={busy || value === '' || (item.type === 'lab' && !observedOn)}>
                            {t('Save with provenance')}
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setMode('view')}>
                            {t('Cancel')}
                        </Button>
                    </div>
                </div>
            )}
        </li>
    );
}

export function FactsPanel({
    facts,
    caseId,
    version,
    canEdit,
    egfr,
}: {
    facts: FactItem[];
    caseId: number;
    version: number;
    canEdit: boolean;
    egfr: Egfr;
}) {
    const groups = facts.reduce<Record<string, FactItem[]>>((acc, f) => ((acc[f.group] ??= []).push(f), acc), {});
    const [open, setOpen] = useState<Record<string, boolean>>({});

    return (
        <Panel
            title={t('Case facts & provenance')}
            id="facts-h"
            actions={<span className="text-muted-foreground text-xs">{t('Originals are never erased')}</span>}
        >
            <div className="space-y-3">
                {Object.entries(groups).map(([group, items]) => {
                    const collapsed = open[group] === false;
                    return (
                        <div key={group}>
                            <button
                                type="button"
                                className="text-muted-foreground flex w-full items-center justify-between text-xs font-semibold tracking-wide uppercase"
                                onClick={() => setOpen((o) => ({ ...o, [group]: collapsed }))}
                                aria-expanded={!collapsed}
                            >
                                {group}
                                <ChevronDown className={`size-3.5 transition-transform ${collapsed ? '-rotate-90' : ''}`} aria-hidden />
                            </button>
                            {!collapsed && (
                                <ul className="divide-y">
                                    {items.map((item) => (
                                        <FactRow key={item.key} item={item} caseId={caseId} version={version} canEdit={canEdit} />
                                    ))}
                                    {group === 'Labs' && (
                                        <li className="py-2.5">
                                            <p className="text-sm font-medium">{t('eGFR')}</p>
                                            <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-sm">
                                                <span className="font-semibold">{egfr.value !== null ? `${egfr.value} mL/min/1.73 m²` : '—'}</span>
                                                {egfr.exact != null && (
                                                    <span className="sr-only">
                                                        {t('exact value')} {egfr.exact}
                                                    </span>
                                                )}
                                                <ProvenanceChip source="calculated" />
                                                <span className="text-muted-foreground text-xs">
                                                    {egfr.equation} · {egfr.status}
                                                    {egfr.reason ? ` (${egfr.reason})` : ''}
                                                </span>
                                            </div>
                                            <p className="text-muted-foreground mt-0.5 text-xs">
                                                {t('Thresholds compare the unrounded value. eGFR is never an authorization by itself.')}
                                            </p>
                                        </li>
                                    )}
                                </ul>
                            )}
                        </div>
                    );
                })}
            </div>
        </Panel>
    );
}
