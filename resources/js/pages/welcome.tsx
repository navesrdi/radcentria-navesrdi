import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { DemoGuide } from '@/components/rc/demo-guide';
import { MarieAvatar } from '@/components/rc/marie';
import { AccessibilityButton, LanguageSelect } from '@/components/rc/preferences';
import { CREATORS } from '@/content/about';
import { useT } from '@/lib/i18n';
import { roleMeta } from '@/lib/roles';
import { type Role, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowRight, ClipboardCheck, FileSignature, FlaskConical, ScanLine, ShieldCheck, Stethoscope } from 'lucide-react';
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

/** The five journey stages that are implemented today (nothing here is a roadmap item). */
const stages = [
    {
        icon: ClipboardCheck,
        title: 'Patient preparation',
        body: 'Pre-screening by chat or checklist before arrival, plain-language preparation and an Imaging Passport QR with no personal data.',
    },
    {
        icon: ShieldCheck,
        title: 'Safety screening',
        body: 'Deterministic CT iodinated-contrast rules (DRAFT), nursing verification with provenance, and an "I have symptoms now" alert that works without the AI.',
    },
    {
        icon: ScanLine,
        title: 'Protocol intelligence',
        body: 'Order-to-protocol compatibility checks, an approved protocol library and a central safety guard that blocks unsafe progression.',
    },
    {
        icon: Stethoscope,
        title: 'Radiologist oversight',
        body: 'Escalations drafted by Marie and sent by a human; explicit, documented decisions; decisions go stale when new safety facts arrive.',
    },
    {
        icon: FileSignature,
        title: 'AfterSign and follow-up',
        body: 'From the signed report to clinician-approved recommendations, acknowledged communication and tracked follow-up.',
    },
];

export default function Welcome() {
    const t = useT();
    const { auth, name, tagline } = usePage<SharedData>().props;
    const { demoMode, institutions, sandbox, repositoryUrl } = usePage<WelcomeProps>().props;
    const [entering, setEntering] = useState<number | null>(null);

    const startSandbox = (institutionId: number, scenario: 'ct' | 'mri' = 'ct') => {
        setEntering(scenario === 'mri' ? -institutionId - 100000 : -institutionId);
        router.post(route('demo.sandbox'), { institution_id: institutionId, scenario }, { onFinish: () => setEntering(null) });
    };

    const enter = (userId: number) => {
        setEntering(userId);
        router.post(route('demo.enter', userId), {}, { onFinish: () => setEntering(null) });
    };

    return (
        <>
            <Head title={t('Intelligence at the Center of Imaging Care')} />
            <DemoBanner />
            <div className="bg-background text-foreground min-h-screen">
                <header className="bg-brand-navy text-white">
                    <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2 px-4 py-5 sm:px-6">
                        <div className="flex items-center gap-2.5">
                            <AppLogoIcon className="size-8 text-teal-300" />
                            <span className="text-lg font-semibold tracking-tight">{name}</span>
                        </div>
                        <nav className="flex flex-wrap items-center gap-2 text-sm" aria-label={t('Site')}>
                            <LanguageSelect tone="onDark" />
                            <AccessibilityButton tone="onDark" />
                            {auth.user ? (
                                <Link href={route('dashboard')} className="rounded-md bg-white/10 px-3 py-1.5 font-medium hover:bg-white/20">
                                    {t('Continue as :name', { name: auth.user.name })}
                                </Link>
                            ) : (
                                <Link href={route('login')} className="rounded-md px-3 py-1.5 text-white/80 hover:bg-white/10 hover:text-white">
                                    {t('Staff log in')}
                                </Link>
                            )}
                        </nav>
                    </div>

                    <div className="mx-auto max-w-6xl px-4 pt-8 pb-16 sm:px-6 lg:pt-12 lg:pb-20">
                        <p className="text-sm font-medium tracking-wide text-teal-300 uppercase">
                            {t('Patient-centered · Radiologist-led · AI-assisted')}
                        </p>
                        <h1 className="mt-3 max-w-3xl text-3xl font-semibold tracking-tight text-balance sm:text-5xl">
                            <span className="sr-only">{name}: </span>
                            {t('Intelligence at the Center of Imaging Care')}
                        </h1>
                        <p className="mt-4 text-lg font-medium text-white sm:text-xl">{tagline}</p>
                        <p className="mt-4 max-w-2xl text-base text-white/80">
                            {t(
                                'A patient-centered care platform that connects patients, nurses, technologists, radiologists and referring physicians along one shared imaging journey, with Marie, an AI assistant that shows its sources and never decides for a clinician.',
                            )}
                        </p>
                    </div>
                </header>

                <main id="main" className="mx-auto max-w-6xl px-4 sm:px-6">
                    {demoMode && institutions.length > 0 && (
                        <section aria-labelledby="demo-heading" className="bg-card -mt-8 rounded-xl border p-4 shadow-sm sm:p-6 lg:p-8">
                            <h2 id="demo-heading" className="text-xl font-semibold">
                                {t('Try it in 3 minutes: follow one synthetic patient')}
                            </h2>
                            <ol className="text-muted-foreground mt-2 grid gap-1 text-sm sm:grid-cols-3">
                                <li>
                                    <strong className="text-foreground">1.</strong> {t('Start a fresh sandbox case: you become the patient.')}
                                </li>
                                <li>
                                    <strong className="text-foreground">2.</strong> {t('Open the guide (bottom right) and follow the steps.')}
                                </li>
                                <li>
                                    <strong className="text-foreground">3.</strong> {t('Switch roles in one click; your case comes with you.')}
                                </li>
                            </ol>
                            <p className="text-muted-foreground mt-2 text-sm">
                                {t('No sign-up. Each role sees only what it is allowed to see; permissions are enforced on the server.')}
                            </p>
                            {sandbox && (
                                <div
                                    id="sandbox-team"
                                    className="mt-4 rounded-lg border border-teal-300 bg-teal-50/60 p-4 dark:border-teal-800 dark:bg-teal-950/40"
                                >
                                    <p className="flex flex-wrap items-center gap-1.5 text-sm font-semibold text-teal-950 dark:text-teal-50">
                                        <FlaskConical className="size-4" aria-hidden />{' '}
                                        {t('Your private sandbox · :institution · case :reference', {
                                            institution: sandbox.institution,
                                            reference: sandbox.reference,
                                        })}
                                    </p>
                                    <p className="mt-1 text-sm text-teal-950/80 dark:text-teal-50/80">
                                        {t(
                                            'These synthetic identities exist only for you. Other visitors cannot see your case or enter as your team.',
                                        )}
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
                                                        className="bg-card hover:bg-accent flex w-full items-center gap-2 rounded-md border px-3 py-2 text-left text-sm disabled:opacity-60"
                                                    >
                                                        <Icon className="size-4 shrink-0 text-teal-800 dark:text-teal-300" aria-hidden="true" />
                                                        <span className="min-w-0 flex-1 truncate">
                                                            <span className="font-medium">{u.roleLabel}</span>{' '}
                                                            <span className="text-muted-foreground">· {u.name}</span>
                                                        </span>
                                                        <span className="text-xs font-medium text-teal-800 dark:text-teal-300">
                                                            {entering === u.id ? t('Entering…') : t('Enter')}
                                                        </span>
                                                    </button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                </div>
                            )}

                            <p className="text-muted-foreground mt-4 text-xs">
                                {t(
                                    'Illustrative, configurable workflow examples, not claims that every institution in either country follows the same process. Both run on the same code.',
                                )}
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
                                                    {inst.preset === 'physician_first' ? t('Physician-first preset') : t('Standing-protocol preset')}
                                                </span>
                                            </div>
                                            <p className="text-muted-foreground mt-1 text-sm">{inst.presetSummary}</p>
                                            <button
                                                type="button"
                                                onClick={() => startSandbox(inst.id)}
                                                disabled={entering !== null}
                                                className="bg-brand-teal mt-3 inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium text-white hover:opacity-90 disabled:opacity-60"
                                            >
                                                <FlaskConical className="size-4" aria-hidden />
                                                {entering === -inst.id ? t('Creating…') : t('Start a fresh sandbox case')}
                                            </button>{' '}
                                            <button
                                                type="button"
                                                onClick={() => startSandbox(inst.id, 'mri')}
                                                disabled={entering !== null}
                                                className="border-brand-teal text-brand-teal mt-3 inline-flex items-center gap-1.5 rounded-md border px-3 py-1.5 text-sm font-medium hover:bg-teal-50 disabled:opacity-60 dark:text-teal-300 dark:hover:bg-teal-950"
                                            >
                                                <FlaskConical className="size-4" aria-hidden />
                                                {entering === -inst.id - 100000 ? t('Creating…') : t('MRI safety sandbox (implant)')}
                                            </button>
                                        </div>
                                        <p className="text-muted-foreground px-4 pt-3 text-xs font-medium">
                                            {t('Shared team (seeded example cases)')}
                                        </p>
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
                                                            className="group hover:bg-accent/60 flex w-full items-center gap-3 px-4 py-3 text-left transition-colors disabled:opacity-60"
                                                        >
                                                            <span className="bg-brand-navy flex size-9 shrink-0 items-center justify-center rounded-md text-teal-300">
                                                                <Icon className="size-4.5" aria-hidden="true" />
                                                            </span>
                                                            <span className="min-w-0 flex-1">
                                                                <span className="block text-sm font-medium">
                                                                    {u.roleLabel}{' '}
                                                                    <span className="text-muted-foreground font-normal">· {u.name}</span>
                                                                </span>
                                                                <span className="text-muted-foreground block text-xs">{t(meta.blurb)}</span>
                                                            </span>
                                                            <span className="text-brand-teal flex shrink-0 items-center gap-1 text-xs font-medium dark:text-teal-300">
                                                                {entering === u.id ? t('Entering…') : t('Enter')}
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

                    <section aria-labelledby="journey-heading" className="py-12">
                        <h2 id="journey-heading" className="text-xl font-semibold">
                            {t('One journey, five connected stages, all working today')}
                        </h2>
                        <ol className="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                            {stages.map((s, i) => (
                                <li key={s.title} className="bg-card rounded-lg border p-4">
                                    <p className="text-muted-foreground text-xs font-semibold">{t('Step :n', { n: i + 1 })}</p>
                                    <s.icon className="text-brand-teal mt-2 size-6 dark:text-teal-300" aria-hidden="true" />
                                    <h3 className="mt-2 font-semibold">{t(s.title)}</h3>
                                    <p className="text-muted-foreground mt-1 text-sm">{t(s.body)}</p>
                                </li>
                            ))}
                        </ol>
                        <p className="text-muted-foreground mt-3 text-xs">
                            {t('Not yet available: MRI safety screening and multimodality technical guidance (planned; see the README).')}
                        </p>
                    </section>

                    <section
                        aria-labelledby="marie-heading"
                        className="bg-card mb-12 flex flex-col gap-4 rounded-xl border p-5 sm:flex-row sm:items-start"
                    >
                        <MarieAvatar size={56} />
                        <div>
                            <h2 id="marie-heading" className="text-lg font-semibold">
                                {t('Meet Marie')}
                            </h2>
                            <p className="text-muted-foreground mt-1 text-sm">
                                {t(
                                    "Marie is RadCentria's AI assistant, named in tribute to Marie Skłodowska-Curie's legacy of bringing science and radiology closer to patients. Marie is software, not a person or a clinician.",
                                )}
                            </p>
                            <p className="text-muted-foreground mt-1 text-sm">
                                {t(
                                    "One assistant follows the whole journey and adapts to each role, within that role's permissions. Clinical status comes from deterministic rules and authorized people; Marie explains, cites retrieved sources and drafts. She never clears, approves or decides.",
                                )}
                            </p>
                        </div>
                    </section>
                </main>

                <footer className="border-t">
                    <div className="text-muted-foreground mx-auto flex max-w-6xl flex-col gap-2 px-4 py-6 text-xs sm:flex-row sm:items-center sm:justify-between sm:px-6">
                        <div className="space-y-1">
                            <p>
                                {t('Created by :names · RadCentria — Brazil (USP RP).', { names: CREATORS.map((c) => c.name).join(' & ') })}{' '}
                                <Link href={route('about')} className="hover:text-foreground underline">
                                    {t('About RadCentria')}
                                </Link>
                            </p>
                            <p>
                                {t(
                                    'RSNA 2026 Vibe Coding Hackathon. Research/demo prototype with synthetic data. Not a medical device; not clinically validated. Not affiliated with or endorsed by RSNA.',
                                )}
                            </p>
                        </div>
                        <a
                            href={repositoryUrl}
                            className="hover:text-foreground shrink-0 underline-offset-2 hover:underline"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            {t('Repository & README')}
                        </a>
                    </div>
                </footer>
            </div>
            <DemoGuide />
        </>
    );
}
