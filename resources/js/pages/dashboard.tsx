import AppLayout from '@/layouts/app-layout';
import { roleMeta } from '@/lib/roles';
import { type BreadcrumbItem, type Role, type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Home', href: '/dashboard' }];

interface DashboardProps {
    role: Role;
    roleLabel: string;
    institution: { name: string; presetLabel: string; presetSummary: string } | null;
    [key: string]: unknown;
}

export default function Dashboard() {
    const { auth } = usePage<SharedData>().props;
    const { role, roleLabel, institution } = usePage<DashboardProps>().props;
    const meta = roleMeta[role];
    const Icon = meta.icon;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Home" />
            <div className="flex flex-1 flex-col gap-6 p-4 lg:p-6">
                <div className="flex items-start gap-4 rounded-xl border bg-white p-5 dark:bg-neutral-900">
                    <span className="bg-brand-navy flex size-11 shrink-0 items-center justify-center rounded-lg text-teal-300">
                        <Icon className="size-5" aria-hidden="true" />
                    </span>
                    <div>
                        <h1 className="text-xl font-semibold">Welcome, {auth.user?.name}</h1>
                        <p className="text-muted-foreground text-sm">
                            Signed in as <strong className="text-foreground font-medium">{roleLabel}</strong>
                            {institution && (
                                <>
                                    {' '}
                                    at <strong className="text-foreground font-medium">{institution.name}</strong>
                                </>
                            )}
                        </p>
                        {institution && (
                            <p className="text-muted-foreground mt-2 text-sm">
                                <span className="bg-accent text-accent-foreground mr-2 rounded-full px-2 py-0.5 text-xs font-medium">
                                    {institution.presetLabel}
                                </span>
                                {institution.presetSummary}
                            </p>
                        )}
                    </div>
                </div>

                <div className="text-muted-foreground rounded-xl border border-dashed p-8 text-center text-sm">
                    Your {roleLabel.toLowerCase()} workspace ({meta.blurb.toLowerCase()}) is being built.
                </div>
            </div>
        </AppLayout>
    );
}
