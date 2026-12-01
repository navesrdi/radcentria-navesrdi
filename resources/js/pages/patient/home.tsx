import { formatDateTime } from '@/components/rc/status';
import PatientLayout from '@/layouts/patient-layout';
import { Head, Link, usePage } from '@inertiajs/react';

import { t } from '@/lib/i18n';
interface Props {
    cases: { id: number; examName: string; stateLabel: string; scheduledAt: string | null }[];
    [key: string]: unknown;
}

export default function PatientHome() {
    const { cases } = usePage<Props>().props;
    return (
        <PatientLayout>
            <Head title={t('My exams')} />
            <h1 className="text-xl font-semibold">{t('My exams')}</h1>
            {cases.length === 0 && <p className="text-muted-foreground text-sm">{t('You have no upcoming imaging exams.')}</p>}
            <ul className="space-y-2">
                {cases.map((c) => (
                    <li key={c.id}>
                        <Link href={route('patient.case', c.id)} className="bg-card block rounded-xl border p-4 hover:border-teal-500">
                            <p className="font-semibold">{c.examName}</p>
                            <p className="text-muted-foreground text-sm">
                                {formatDateTime(c.scheduledAt)} · {c.stateLabel}
                            </p>
                        </Link>
                    </li>
                ))}
            </ul>
        </PatientLayout>
    );
}
