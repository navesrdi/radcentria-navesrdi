import { Panel } from '@/components/rc/fields';
import { formatDate } from '@/components/rc/status';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Head, router, usePage } from '@inertiajs/react';
import { CloudOff, Download, Radio } from 'lucide-react';
import { useState } from 'react';

interface Props {
    mode: 'live' | 'offline';
    reason: string | null;
    patients: { id: string; name: string; birthDate: string | null; gender: string }[];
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
            <CloudOff className="size-3.5" aria-hidden /> Offline — labeled local fixtures
        </span>
    );
}

export default function FhirPage() {
    const { mode, reason, patients, baseUrl } = usePage<Props>().props;
    const [busy, setBusy] = useState<string | null>(null);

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
                        Reads one synthetic Patient and their ImagingStudy resources from the SIIM Hackathon FHIR server ({baseUrl}) and opens a new case. Imported facts are
                        marked “Imported · SIIM FHIR (live)”. Checklist answers still come from the patient and nursing — missing items are never assumed negative.
                    </p>
                    {mode === 'offline' && (
                        <p className="mt-2 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                            The live server is not available ({reason}). The patients below are <strong>local offline fixtures</strong>, not data from the SIIM server.
                        </p>
                    )}
                </div>
                <Panel title={mode === 'live' ? 'Patients returned by Patient?name=SIIM' : 'Offline fixtures'} id="fhir-h">
                    {patients.length === 0 ? (
                        <p className="text-muted-foreground text-sm">No patients returned.</p>
                    ) : (
                        <ul className="divide-y">
                            {patients.map((p) => (
                                <li key={p.id} className="flex flex-wrap items-center justify-between gap-2 py-2.5">
                                    <div>
                                        <p className="text-sm font-medium">{p.name}</p>
                                        <p className="text-muted-foreground text-xs">
                                            Patient/{p.id} · {p.gender} · born {p.birthDate ? formatDate(p.birthDate) : 'unknown (cannot import)'}
                                        </p>
                                    </div>
                                    <Button
                                        size="sm"
                                        disabled={busy !== null || !p.birthDate}
                                        onClick={() => {
                                            setBusy(p.id);
                                            router.post(route('fhir.import'), { fhir_id: p.id }, { onFinish: () => setBusy(null) });
                                        }}
                                    >
                                        <Download className="size-4" /> {busy === p.id ? 'Importing…' : 'Import as new case'}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </AppLayout>
    );
}
