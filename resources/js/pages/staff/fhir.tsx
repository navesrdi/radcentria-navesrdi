import { Panel } from '@/components/rc/fields';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { CloudOff, Download, FlaskConical, Radio } from 'lucide-react';
import { useState } from 'react';

interface FhirPatient {
    id: string;
    name: string;
    birthDate: string | null;
    birthDatePrecision: string | null;
    gender: string;
    source: 'live' | 'fixture';
}

interface Props {
    mode: 'live' | 'offline';
    liveStatus: 'retrieved' | 'empty' | 'failed' | 'unavailable';
    reason: string | null;
    patients: FhirPatient[];
    fixtures: FhirPatient[];
    baseUrl: string;
    [key: string]: unknown;
}

export function FhirBadge({ mode }: { mode: 'live' | 'offline' }) {
    return mode === 'live' ? (
        <span className="inline-flex items-center gap-1 rounded-full bg-teal-100 px-2 py-0.5 text-xs font-semibold text-teal-900 ring-1 ring-teal-300 ring-inset dark:bg-teal-950 dark:text-teal-100">
            <Radio className="size-3.5" aria-hidden /> Live — SIIM FHIR server
        </span>
    ) : (
        <span className="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900 ring-1 ring-amber-300 ring-inset dark:bg-amber-950 dark:text-amber-100">
            <CloudOff className="size-3.5" aria-hidden /> Live server unavailable
        </span>
    );
}

function PatientRow({ p, busy, onImport }: { p: FhirPatient; busy: string | null; onImport: (p: FhirPatient) => void }) {
    return (
        <li className="flex flex-wrap items-center justify-between gap-2 py-2.5">
            <div>
                <p className="text-sm font-medium">{p.name}</p>
                <p className="text-muted-foreground text-xs">
                    Patient/{p.id} · administrative gender: {p.gender} · born{' '}
                    {p.birthDate
                        ? `${p.birthDate}${p.birthDatePrecision && p.birthDatePrecision !== 'day' ? ` (${p.birthDatePrecision} only)` : ''}`
                        : 'unknown (cannot import)'}
                </p>
            </div>
            <Button
                size="sm"
                variant={p.source === 'fixture' ? 'outline' : 'default'}
                disabled={busy !== null || !p.birthDate}
                onClick={() => onImport(p)}
            >
                <Download className="size-4" />{' '}
                {busy === p.id ? 'Importing…' : p.source === 'fixture' ? 'Import fixture as new case' : 'Import as new case'}
            </Button>
        </li>
    );
}

export default function FhirPage() {
    const { mode, liveStatus, reason, patients, fixtures, baseUrl } = usePage<Props>().props;
    const [busy, setBusy] = useState<string | null>(null);
    const importPatient = (p: FhirPatient) => {
        setBusy(p.id);
        router.post(route('fhir.import'), { fhir_id: p.id, source: p.source }, { onFinish: () => setBusy(null) });
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Import from SIIM FHIR', href: '/fhir' }]}>
            <Head title="Import from SIIM FHIR" />
            <div className="max-w-4xl space-y-4 p-4 lg:p-6">
                <div>
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-xl font-semibold">Import a synthetic patient from SIIM FHIR</h1>
                        <FhirBadge mode={mode} />
                    </div>
                    <p className="text-muted-foreground mt-1 text-sm">
                        Reads one synthetic Patient and their ImagingStudy resources from the SIIM Hackathon FHIR server ({baseUrl}) and opens a new
                        case. Each imported fact shows where it came from and whether the read was complete. Checklist answers still come from the
                        patient and nursing — missing items are never assumed negative. FHIR administrative gender is not used as clinical sex.
                    </p>
                </div>

                <Panel title="Live: Patient?name=SIIM" id="fhir-live-h">
                    {liveStatus === 'retrieved' && (
                        <ul className="divide-y">
                            {patients.map((p) => (
                                <PatientRow key={p.id} p={p} busy={busy} onImport={importPatient} />
                            ))}
                        </ul>
                    )}
                    {liveStatus === 'empty' && (
                        <p className="text-muted-foreground text-sm">The server answered, but returned no patients for this search.</p>
                    )}
                    {(liveStatus === 'failed' || liveStatus === 'unavailable') && (
                        <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                            The live server is not available ({reason}). Nothing below is presented as live data. You can still import a labeled
                            offline fixture.
                        </p>
                    )}
                </Panel>

                <Panel
                    title="Offline fixtures (not from the server)"
                    id="fhir-fixtures-h"
                    actions={
                        <span className="inline-flex items-center gap-1 text-xs font-medium text-amber-800 dark:text-amber-300">
                            <FlaskConical className="size-3.5" aria-hidden /> written locally, labeled on every imported fact
                        </span>
                    }
                >
                    <ul className="divide-y">
                        {fixtures.map((p) => (
                            <PatientRow key={p.id} p={p} busy={busy} onImport={importPatient} />
                        ))}
                    </ul>
                </Panel>
            </div>
        </AppLayout>
    );
}
