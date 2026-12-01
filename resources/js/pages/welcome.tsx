import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { DemoGuide } from '@/components/rc/demo-guide';
import { roleMeta } from '@/lib/roles';
import { type Role, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowRight, BookOpenCheck, FlaskConical, GitBranch, QrCode, ShieldCheck } from 'lucide-react';
import { useState } from 'react';

interface DemoUser {
    id: number;
    name: string;
    title: string | null;
    role: Role;
    roleLabel: string;
}

interface DemoInstitution {
    id: number;
    name: string;
    country: string;
    preset: string;
    presetLabel: string;
    exampleLabel: string;
    presetSummary: string;
    users: DemoUser[];
}

interface SandboxInfo {
    caseId: number;
    reference: string;
    institutionId: number;
    institution: string;
    users: DemoUser[];
}

interface WelcomeProps {
    demoMode: boolean;
    institutions: DemoInstitution[];
    sandbox: SandboxInfo | null;
    repositoryUrl: string;
    [key: string]: unknown;
}

const pillars = [
    {
        icon: GitBranch,
        title: 'One shared, versioned case',
        body: 'Patient, nurse, technologist and radiologist work on the same case. Original answers are never erased; every change keeps its provenance.',
    },
    {
        icon: BookOpenCheck,
        title: 'Evidence-grounded agent',
        body: 'A role-aware AI shows its tool steps and exact sources, separates deterministic rules from the model, and abstains when unsupported.',
    },
    {
        icon: ShieldCheck,
        title: 'Radiologist-led workflow',
        body: 'Institution-configurable routing (standing protocol or physician-first). The AI drafts; clinicians decide.',
    },
    {
        icon: QrCode,
        title: 'Imaging Passport',
        body: 'Pre-screening completed before arrival, handed off through a secure QR that carries no personal data.',
    },
];

export default function Welcome() {
    const { auth, name, tagline } = usePage<SharedData>().props;
    const { demoMode, institutions, sandbox, repositoryUrl } = usePage<WelcomeProps>().props;
    const [entering, setEntering] = useState<number | null>(null);

    const startSandbox = (institutionId: number) => {
        setEntering(-institutionId);
        router.post(route('demo.sandbox'), { institution_id: institutionId }, { onFinish: () => setEntering(null) });
    };

    const enter = (userId: number) => {
        setEntering(userId);
        router.post(route('demo.enter', userId), {}, { onFinish: () => setEntering(null) });
    };

    return (
        <>
            <Head title="Intelligence at the center of imaging care" />
            <DemoBanner />
            <div className="bg-background text-foreground min-h-screen">
                <header className="bg-brand-navy text-white">
                    <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2 px-4 py-5 sm:px-6">
                        <div className="flex items-center gap-2.5">
                            <AppLogoIcon className="size-8 text-teal-300" />
                            <span className="text-lg font-semibold tracking-tight">{name}</span>
                        </div>
                        <nav className="flex items-center gap-2 text-sm">
                            {auth.user ? (
                                <Link href={route('dashboard')} className="rounded-md bg-white/10 px-4 py-1.5 font-medium hover:bg-white/20">
                                    Continue as {auth.user.name}
                                </Link>
                            ) : (
                                <Link href={route('login')} className="rounded-md px-4 py-1.5 text-white/80 hover:bg-white/10 hover:text-white">
                                    Staff log in
                                </Link>
                            )}
                        </nav>
                    </div>

                    <div className="mx-auto max-w-6xl px-4 pt-8 pb-16 sm:px-6 lg:pt-14 lg:pb-20">
                        <p className="text-sm font-medium tracking-wide text-teal-300 uppercase">Patient-centered · Radiologist-led · AI-powered</p>
                        <h1 className="mt-3 max-w-3xl text-3xl font-semibold tracking-tight text-balance sm:text-5xl">
                            Intelligence at the center of imaging care.
                        </h1>
                        <p className="mt-5 max-w-2xl text-lg text-white/80">
                            One shared imaging case, a role-aware agent with evidence-grounded answers, and an institution-configurable workflow, from
                            CT contrast pre-screening to the radiologist&rsquo;s documented decision.
                        </p>
                        <p className="mt-6 text-base font-medium text-white">{tagline}</p>
                    </div>
                </header>

                <main className="mx-auto max-w-6xl px-4 sm:px-6">
                    {demoMode && institutions.length > 0 && (
                        <section
                            aria-labelledby="demo-heading"
                            className="-mt-8 rounded-xl border bg-white p-4 shadow-sm sm:p-6 lg:p-8 dark:bg-neutral-900"
                        >
                            <div className="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
                                <div>
                                    <h2 id="demo-heading" className="text-xl font-semibold">
                                        Try it: enter as any synthetic team member
                                    </h2>
                                    <p className="text-muted-foreground mt-1 text-sm">
                                        One click, no sign-up. Each role sees only what it is allowed to see; permissions are enforced on the server.
                                    </p>
                                    <p className="text-muted-foreground mt-1 text-sm">
                                        <strong className="text-foreground">Suggested path:</strong> start a fresh sandbox case (you become the
                                        patient) → complete pre-screening → come back here and enter as your sandbox Nurse → Technologist →
                                        Radiologist. Each opens your sandbox case directly. The shared team below works on the seeded example cases.
                                    </p>
                                </div>
                            </div>
                            {sandbox && (
                                <div
                                    id="sandbox-team"
                                    className="mt-4 rounded-lg border border-teal-300 bg-teal-50/60 p-4 dark:border-teal-800 dark:bg-teal-950/40"
                                >
                                    <p className="flex items-center gap-1.5 text-sm font-semibold text-teal-950 dark:text-teal-50">
                                        <FlaskConical className="size-4" aria-hidden /> Your private sandbox · {sandbox.institution} · case{' '}
                                        {sandbox.reference}
                                    </p>
                                    <p className="mt-1 text-sm text-teal-950/80 dark:text-teal-50/80">
                                        These synthetic identities exist only for you. Other visitors cannot see your case or enter as your team.
                                    </p>
                                    <ul className="mt-3 grid gap-2 sm:grid-cols-2">
                                        {sandbox.users.map((u) => {
                                            const meta = roleMeta[u.role];
                                            const Icon = meta.icon;
                                            return (
                                                <li key={u.id}>
                                                    <button
                                                        type="button"
                                                        onClick={() => enter(u.id)}
                                                        disabled={entering !== null}
                                                        className="focus-visible:ring-ring flex w-full items-center gap-2 rounded-md border bg-white px-3 py-2 text-left text-sm hover:bg-neutral-50 focus-visible:ring-2 focus-visible:outline-none disabled:opacity-60 dark:bg-neutral-900"
                                                    >
                                                        <Icon className="size-4 shrink-0 text-teal-800 dark:text-teal-300" aria-hidden="true" />
                                                        <span className="min-w-0 flex-1 truncate">
                                                            <span className="font-medium">{u.roleLabel}</span>{' '}
                                                            <span className="text-muted-foreground">· {u.name}</span>
                                                        </span>
                                                        <span className="text-xs font-medium text-teal-800 dark:text-teal-300">
                                                            {entering === u.id ? 'Entering…' : 'Enter'}
                                                        </span>
                                                    </button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                </div>
                            )}

                            <p className="text-muted-foreground mt-4 text-xs">
                                Illustrative workflow examples — not claims that every institution in either country follows the same process. Both
                                run on the same code; an admin can switch the preset and toggles.
                            </p>
                            <div className="mt-3 grid gap-6 lg:grid-cols-2">
                                {institutions.map((inst) => (
                                    <div key={inst.id} className="min-w-0 rounded-lg border">
                                        <div className="border-b p-4">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <div className="min-w-0">
                                                    <h3 className="font-semibold">{inst.name}</h3>
                                                    <p className="text-muted-foreground text-xs">{inst.exampleLabel}</p>
                                                </div>
                                                <span className="bg-accent text-accent-foreground rounded-full px-2.5 py-0.5 text-xs font-medium">
                                                    {inst.preset === 'physician_first' ? 'Physician-first preset' : 'Standing-protocol preset'}
                                                </span>
                                            </div>
                                            <p className="text-muted-foreground mt-1 text-sm">{inst.presetSummary}</p>
                                            <button
                                                type="button"
                                                onClick={() => startSandbox(inst.id)}
                                                disabled={entering !== null}
                                                className="bg-brand-teal mt-3 inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium text-white hover:opacity-90 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none disabled:opacity-60"
                                            >
                                                <FlaskConical className="size-4" aria-hidden />
                                                {entering === -inst.id ? 'Creating…' : 'Start a fresh sandbox case'}
                                            </button>
                                        </div>
                                        <ul className="divide-y">
                                            {inst.users.map((u) => {
                                                const meta = roleMeta[u.role];
                                                const Icon = meta.icon;
                                                return (
                                                    <li key={u.id}>
                                                        <button
                                                            type="button"
                                                            onClick={() => enter(u.id)}
                                                            disabled={entering !== null}
                                                            className="group hover:bg-accent/60 focus-visible:ring-ring flex w-full items-center gap-3 px-4 py-3 text-left transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:opacity-60"
                                                        >
                                                            <span className="bg-brand-navy flex size-9 shrink-0 items-center justify-center rounded-md text-teal-300">
                                                                <Icon className="size-4.5" aria-hidden="true" />
                                                            </span>
                                                            <span className="min-w-0 flex-1">
                                                                <span className="block text-sm font-medium">
                                                                    {u.roleLabel}{' '}
                                                                    <span className="text-muted-foreground font-normal">· {u.name}</span>
                                                                </span>
                                                                <span className="text-muted-foreground block truncate text-xs">{meta.blurb}</span>
                                                            </span>
                                                            <span className="text-brand-teal flex shrink-0 items-center gap-1 text-xs font-medium">
                                                                {entering === u.id ? 'Entering…' : 'Enter'}
                                                                <ArrowRight
                                                                    className="size-3.5 transition-transform group-hover:translate-x-0.5"
                                                                    aria-hidden="true"
                                                                />
                                                            </span>
                                                        </button>
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    </div>
                                ))}
                            </div>
                        </section>
                    )}

                    <section aria-label="What RadCentria does" className="grid gap-6 py-14 sm:grid-cols-2 lg:grid-cols-4">
                        {pillars.map((p) => (
                            <div key={p.title}>
                                <p.icon className="text-brand-teal size-6" aria-hidden="true" />
                                <h3 className="mt-3 font-semibold">{p.title}</h3>
                                <p className="text-muted-foreground mt-1.5 text-sm">{p.body}</p>
                            </div>
                        ))}
                    </section>
                </main>

                <footer className="border-t">
                    <div className="text-muted-foreground mx-auto flex max-w-6xl flex-col gap-2 px-4 py-6 text-xs sm:flex-row sm:items-center sm:justify-between sm:px-6">
                        <p>
                            Brazilian Wave · RSNA 2026 Vibe Coding Hackathon. Research/demo prototype with synthetic data. Not a medical device; not
                            clinically validated. Not affiliated with or endorsed by RSNA.
                        </p>
                        <a
                            href={repositoryUrl}
                            className="hover:text-foreground shrink-0 underline-offset-2 hover:underline"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            Repository &amp; README
                        </a>
                    </div>
                </footer>
            </div>
            <DemoGuide />
        </>
    );
}
