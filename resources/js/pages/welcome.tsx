import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { CenterOfCare } from '@/components/rc/center-of-care';
import { DemoGuide } from '@/components/rc/demo-guide';
import { MarieAvatar } from '@/components/rc/marie';
import { AccessibilityButton, LanguageSelect } from '@/components/rc/preferences';
import { CREATORS } from '@/content/about';
import { switchDemoRole } from '@/lib/demo-switch';
import { useT } from '@/lib/i18n';
import { roleMeta } from '@/lib/roles';
import { type Role, type SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowRight,
    BadgeCheck,
    BookOpen,
    ClipboardCheck,
    FileInput,
    FileSignature,
    FlaskConical,
    GitBranch,
    HeartPulse,
    QrCode,
    Route,
    ScanLine,
    ShieldCheck,
    Sparkles,
    Stethoscope,
    UsersRound,
} from 'lucide-react';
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
    release: { version: string; commit: string | null };
    [key: string]: unknown;
}

type Avail = 'now' | 'simulated' | 'planned';

/** The single RadCentria journey (radiologist-led). Each stage is tied to what is actually available today. */
const JOURNEY: { icon: typeof Route; title: string; body: string; features: { label: string; avail: Avail }[] }[] = [
    {
        icon: FileInput,
        title: 'Medical order',
        body: 'The requisition is interpreted with the exact excerpt for every field; missing or conflicting data is asked, never guessed.',
        features: [
            { label: 'Free text, structured and FHIR ServiceRequest', avail: 'now' },
            { label: 'RIS / HIS / EHR connectors', avail: 'planned' },
        ],
    },
    {
        icon: ClipboardCheck,
        title: 'Patient preparation & pre-screening',
        body: 'Education, preparation, questions and step-by-step pre-screening at home; an Imaging Passport for arrival.',
        features: [
            { label: 'Step-by-step pre-screening', avail: 'now' },
            { label: 'Imaging Passport', avail: 'now' },
        ],
    },
    {
        icon: UsersRound,
        title: 'Nursing verification',
        body: 'The nurse verifies every answer with provenance; unknown is never treated as "no"; urgent symptoms are escalated.',
        features: [
            { label: 'Nursing verification', avail: 'now' },
            { label: 'Urgent-symptom alert', avail: 'now' },
        ],
    },
    {
        icon: ShieldCheck,
        title: 'Radiologist review & authorization',
        body: "Marie's protocol recommendation, safety findings and references, ready for review. The radiologist approves, modifies, requests information or declines.",
        features: [
            { label: "Marie's protocol recommendation", avail: 'now' },
            { label: 'Contrast and MRI safety rules', avail: 'now' },
            { label: 'Evidence with sources', avail: 'now' },
        ],
    },
    {
        icon: ScanLine,
        title: 'Technologist safety verification & acquisition',
        body: 'The technologist receives the authorized protocol, verifies safety and acquires; any new concern returns to the radiologist.',
        features: [
            { label: 'Safety check re-validated on the server', avail: 'now' },
            { label: 'Acquisition step', avail: 'simulated' },
        ],
    },
    {
        icon: FileSignature,
        title: 'Radiology reporting',
        body: 'The radiologist signs the report; explicit recommendations are detected from the report text only.',
        features: [{ label: 'Synthetic signed report', avail: 'simulated' }],
    },
    {
        icon: HeartPulse,
        title: 'AfterSign — communication & follow-up',
        body: 'Clinician-approved communication of recommendations to the referring physician and the patient, with tracked follow-up.',
        features: [
            { label: 'AfterSign', avail: 'now' },
            { label: 'Acknowledgement tracking', avail: 'now' },
        ],
    },
];

/** Existing institutional systems around RadCentria. Only the SIIM test server is actually read today; nothing else is connected. */
const SYSTEMS: { title: string; body: string; avail: Avail }[] = [
    { title: 'EHR (such as Epic)', body: 'Orders, results and in-basket', avail: 'planned' },
    { title: 'RIS', body: 'Scheduling and exam workflow', avail: 'planned' },
    { title: 'PACS', body: 'Images and reports', avail: 'planned' },
    { title: 'Patient portal', body: 'Messages and instructions', avail: 'planned' },
    { title: 'SIIM FHIR test server', body: 'Synthetic FHIR R5 data', avail: 'now' },
];

/** Interoperability standards, implemented vs planned (truthful: see README "Built to connect, not replace"). */
const STANDARDS: { avail: Avail; title: string; items: { label: string }[] }[] = [
    {
        avail: 'now',
        title: 'Implemented in this demo',
        items: [
            {
                label: 'FHIR R5 read (Patient, ImagingStudy, ServiceRequest) from the SIIM hackathon server: read-only, with labeled offline fixtures',
            },
            { label: 'FHIR ServiceRequest status and intent mapping for imaging orders' },
        ],
    },
    {
        avail: 'planned',
        title: 'Planned (not built)',
        items: [
            { label: 'HL7 v2 messaging (ADT, ORM, ORU)' },
            { label: 'DICOM / DICOMweb study access' },
            { label: 'Writing tasks and notifications back to the EHR' },
            { label: 'SMART on FHIR launch' },
        ],
    },
];

const CAPABILITIES: { icon: typeof Route; title: string; body: string }[] = [
    {
        icon: QrCode,
        title: 'Imaging Passport',
        body: 'Single-use handoff from home to the nursing desk, with an accessible code alternative to the QR.',
    },
    {
        icon: Route,
        title: 'Patient Journey',
        body: 'Plain-language portal: one next step, step-by-step questions, three languages, accessibility settings.',
    },
    {
        icon: BadgeCheck,
        title: 'Clinical Readiness',
        body: 'Every blocking finding is checked on its own; nothing proceeds until an authorized human resolves it.',
    },
    {
        icon: HeartPulse,
        title: 'CareLoop',
        body: 'One care timeline, "what to do now" for each role and post-exam tasks keep the whole team on the same state.',
    },
    {
        icon: Sparkles,
        title: 'Evidence-grounded assistance',
        body: 'Marie cites only sources retrieved for the answer, shows its origin and can abstain.',
    },
    {
        icon: ScanLine,
        title: 'MRI Safety Navigator',
        body: 'Structured documentation and verification of implants and devices; it never assigns an MR status.',
    },
    {
        icon: GitBranch,
        title: 'Institutional workflows',
        body: 'One RadCentria workflow: patient-centered, radiologist-led, AI-assisted. Site settings can never disable safety gates; policy versioned per case.',
    },
    {
        icon: FileSignature,
        title: 'AfterSign',
        body: 'From the signed report to approved communications and tracked follow-up, with mandatory human approval.',
    },
];

/** `label` (already translated) replaces the default chip text. */
function AvailChip({ avail, label }: { avail: Avail; label?: string }) {
    const t = useT();
    const map = {
        now: { text: 'Available', cls: 'bg-teal-50 text-teal-900 ring-teal-400 dark:bg-teal-950 dark:text-teal-100' },
        simulated: { text: 'Simulated', cls: 'bg-amber-50 text-amber-950 ring-amber-400 dark:bg-amber-950 dark:text-amber-50' },
        planned: { text: 'Planned', cls: 'bg-neutral-100 text-neutral-800 ring-neutral-300 dark:bg-neutral-800 dark:text-neutral-100' },
    }[avail];
    return (
        <span className={`inline-block rounded px-1 py-px text-[10px] font-semibold whitespace-nowrap ring-1 ${map.cls}`}>
            {label ?? t(map.text)}
        </span>
    );
}

export default function Welcome() {
    const t = useT();
    const { auth, name } = usePage<SharedData>().props;
    const { demoMode, institutions, sandbox, repositoryUrl, release } = usePage<WelcomeProps>().props;
    const [entering, setEntering] = useState<number | null>(null);

    type Scenario = 'ct' | 'mri' | 'routine' | 'urgent' | 'protocol' | 'aftersign';
    // One fictitious demo institution, one workflow: no country or workflow choice before starting.
    const demoInst = institutions[0] ?? null;
    const judgeInst = demoInst?.id ?? null;
    const [judgeScenario, setJudgeScenario] = useState<Scenario | null>(null);
    const SCENARIOS: { key: Scenario; title: string; detail: string }[] = [
        { key: 'routine', title: 'Routine imaging journey', detail: 'The whole journey without exceptions.' },
        { key: 'ct', title: 'Contrast safety', detail: 'A prior reaction: clinical review before contrast.' },
        { key: 'mri', title: 'MRI safety', detail: 'An implant the patient cannot identify: human verification.' },
        { key: 'protocol', title: 'Protocol Intelligence', detail: 'An order interpreted in context, with a protocol proposal.' },
        { key: 'urgent', title: 'Urgent handoff', detail: 'Symptoms reported now: acknowledge, assess, resolve.' },
        { key: 'aftersign', title: 'AfterSign', detail: 'After the signed report: recommendation, communication, follow-up.' },
    ];
    const startSandbox = (institutionId: number, scenario: Scenario = 'ct') => {
        setJudgeScenario(scenario);
        setEntering(scenario === 'mri' ? -institutionId - 100000 : -institutionId);
        switchDemoRole(route('demo.sandbox'), { institution_id: institutionId, scenario }, () => setEntering(null));
    };

    const enter = (userId: number) => {
        setEntering(userId);
        switchDemoRole(route('demo.enter', userId), {}, () => setEntering(null));
    };

    const h2 = 'text-2xl font-semibold tracking-tight';

    return (
        <>
            <Head title={t('Intelligence at the Center of Imaging Care')} />
            <DemoBanner />
            <div className="bg-background text-foreground min-h-screen">
                <header className="bg-brand-navy text-white">
                    <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2 px-4 py-4 sm:px-6">
                        <div className="flex items-center gap-2.5">
                            <AppLogoIcon className="size-8 text-teal-300" />
                            <span className="text-lg font-semibold tracking-tight">{name}</span>
                        </div>
                        <nav className="flex flex-wrap items-center gap-2 text-sm" aria-label={t('Site')}>
                            <Link
                                href={route('about')}
                                className="hidden rounded-md px-2 py-1.5 text-white/80 hover:bg-white/10 hover:text-white sm:inline-block"
                            >
                                {t('About')}
                            </Link>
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

                    {/* 1. Hero + 2. Center of Care: the value proposition in one screen */}
                    <div className="mx-auto grid max-w-6xl items-center gap-8 px-4 pt-6 pb-14 sm:px-6 lg:grid-cols-[1.15fr_1fr] lg:pt-10 lg:pb-16">
                        <div>
                            <h1 className="text-3xl font-semibold tracking-tight text-balance sm:text-5xl">
                                <span className="sr-only">{name}: </span>
                                {t('Intelligence at the Center of Imaging Care.')}
                            </h1>
                            <p className="mt-4 max-w-2xl text-base text-white/85 sm:text-lg">
                                {t(
                                    'From the imaging order to follow-up, RadCentria connects patients, healthcare professionals, and evidence-based intelligence throughout the imaging journey.',
                                )}
                            </p>
                            <p className="mt-4 text-lg font-semibold text-teal-300 sm:text-xl">
                                {t('One patient. One journey. One connected care team.')}
                            </p>
                            <p className="mt-1 text-sm font-medium tracking-wide text-white/80 uppercase">
                                {t('Patient-centered. Radiologist-led. AI-assisted.')}
                            </p>
                            {/* Exactly one dominant call to action: the guided sandbox (same as the judge section). */}
                            <div className="mt-6 flex flex-wrap items-center gap-x-5 gap-y-3">
                                {demoMode && demoInst ? (
                                    <button
                                        type="button"
                                        disabled={entering !== null}
                                        onClick={() => {
                                            localStorage.setItem('demo-guide-open', 'true');
                                            startSandbox(demoInst.id);
                                        }}
                                        className="bg-brand-teal focus-visible:ring-offset-brand-navy inline-flex min-h-12 items-center gap-2 rounded-md px-5 text-base font-semibold text-white shadow-md hover:opacity-90 focus-visible:ring-2 focus-visible:ring-teal-300 focus-visible:ring-offset-2 focus-visible:outline-none disabled:opacity-60"
                                    >
                                        <FlaskConical className="size-5" aria-hidden />
                                        {entering === -demoInst.id && judgeScenario === 'ct' ? t('Creating…') : t('Start the guided demo')}
                                    </button>
                                ) : (
                                    <a
                                        href="#journey"
                                        className="bg-brand-teal inline-flex min-h-11 items-center gap-1.5 rounded-md px-4 text-sm font-semibold text-white hover:opacity-90"
                                    >
                                        {t('Explore the patient journey')} <ArrowDown className="size-4" aria-hidden />
                                    </a>
                                )}
                                {demoMode && demoInst && (
                                    <a
                                        href="#journey"
                                        className="inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-white/90 underline underline-offset-4 hover:text-white"
                                    >
                                        {t('Explore the patient journey')} <ArrowDown className="size-4" aria-hidden />
                                    </a>
                                )}
                                {demoMode && (
                                    <a
                                        href="#demo"
                                        className="inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-white/90 underline underline-offset-4 hover:text-white"
                                    >
                                        {t('Explore on your own')}
                                    </a>
                                )}
                            </div>
                        </div>
                        <section aria-labelledby="center-heading" className="rounded-2xl bg-white/[0.04] p-2 text-white">
                            <h2 id="center-heading" className="sr-only">
                                {t('Center of Care')}
                            </h2>
                            <CenterOfCare className="mx-auto w-full max-w-[26rem]" />
                            <p className="mt-1 px-2 pb-2 text-center text-sm text-white/80">
                                {t(
                                    'The patient stays at the center of the experience; the radiologist leads clinical decisions; Marie assists every role.',
                                )}
                            </p>
                        </section>
                    </div>
                </header>

                <main id="main" className="mx-auto max-w-6xl space-y-16 px-4 py-12 sm:px-6">
                    {/* 3. The complete imaging journey */}
                    {demoMode && institutions.length > 0 && (
                        <section
                            aria-labelledby="judge-heading"
                            className="border-brand-teal -mt-4 rounded-2xl border-2 bg-teal-50/60 p-5 sm:p-6 dark:bg-teal-950/40"
                        >
                            <h2 id="judge-heading" className="text-xl font-semibold">
                                {t('Are you a hackathon judge?')}
                            </h2>
                            <p className="mt-1 text-sm">
                                {t(
                                    'Explore RadCentria through a complete, interactive patient journey. No account setup or additional device required.',
                                )}
                            </p>
                            <p className="text-muted-foreground mt-1 text-sm">
                                {t(
                                    'You follow one synthetic patient through the patient, nursing, radiologist and technologist views, with a Judge Guide at every step.',
                                )}
                            </p>
                            <div className="mt-3 flex flex-wrap gap-2">
                                {demoInst && (
                                    <button
                                        type="button"
                                        disabled={entering !== null}
                                        onClick={() => {
                                            localStorage.setItem('demo-guide-open', 'true');
                                            startSandbox(demoInst.id);
                                        }}
                                        className="border-brand-teal text-brand-teal bg-card inline-flex min-h-12 items-center gap-1.5 rounded-md border-2 px-5 text-base font-semibold hover:bg-teal-50 disabled:opacity-60 dark:text-teal-300 dark:hover:bg-teal-950"
                                    >
                                        <FlaskConical className="size-5" aria-hidden />
                                        {entering === -demoInst.id && judgeScenario === 'ct' ? t('Creating…') : t('Start a fresh sandbox case')}
                                    </button>
                                )}
                                <a href="#demo" className="inline-flex min-h-12 items-center gap-1.5 rounded-md border px-4 text-sm font-semibold">
                                    {t('Explore on your own')}
                                </a>
                            </div>
                            <fieldset className="mt-4 min-w-0">
                                <legend className="text-sm font-semibold">{t('Or start one focused clinical scenario:')}</legend>
                                <ul className="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                    {SCENARIOS.map((s) => (
                                        <li key={s.key}>
                                            <button
                                                type="button"
                                                disabled={entering !== null || !judgeInst}
                                                onClick={() => {
                                                    localStorage.setItem('demo-guide-open', 'true');
                                                    startSandbox(judgeInst!, s.key);
                                                }}
                                                className="bg-card hover:border-brand-teal flex h-full w-full min-w-0 flex-col items-start rounded-lg border p-3 text-left break-words disabled:opacity-60"
                                            >
                                                <span className="text-sm font-semibold">
                                                    {entering !== null && judgeScenario === s.key ? t('Creating…') : t(s.title)}
                                                </span>
                                                <span className="text-muted-foreground mt-0.5 text-xs">{t(s.detail)}</span>
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            </fieldset>
                            <p className="text-muted-foreground mt-2 text-xs">
                                {t(
                                    'This is a public demo with synthetic data: it does not identify or authenticate judges and grants no special privileges.',
                                )}
                            </p>
                        </section>
                    )}

                    <section id="journey" aria-labelledby="journey-heading" className="scroll-mt-6">
                        <h2 id="journey-heading" className={h2}>
                            {t('The complete imaging journey')}
                        </h2>
                        <p className="text-muted-foreground mt-1 text-sm">
                            {t(
                                'Some steps can run in parallel, but acquisition always requires a valid radiologist protocol authorization and satisfied safety checks. Marie assists every step.',
                            )}
                        </p>
                        <ol className="relative mt-6 space-y-5 border-l-2 border-teal-600/40 pl-6 xl:grid xl:grid-cols-7 xl:gap-3 xl:space-y-0 xl:border-t-2 xl:border-l-0 xl:pt-6 xl:pl-0">
                            {JOURNEY.map((s, i) => (
                                <li key={s.title} className="relative">
                                    <span
                                        aria-hidden
                                        className="bg-brand-teal absolute top-1 -left-[33px] flex size-4 items-center justify-center rounded-full ring-4 ring-[var(--background)] xl:-top-[33px] xl:left-0"
                                    />
                                    <p className="text-muted-foreground text-xs font-semibold">{t('Step :n', { n: i + 1 })}</p>
                                    <h3 className="mt-1 flex items-center gap-1.5 font-semibold">
                                        <s.icon className="text-brand-teal size-5 shrink-0 dark:text-teal-300" aria-hidden /> {t(s.title)}
                                    </h3>
                                    <p className="text-muted-foreground mt-1 text-sm">{t(s.body)}</p>
                                    <ul className="mt-2 space-y-1 text-xs">
                                        {s.features.map((f) => (
                                            <li key={f.label} className="flex flex-wrap items-center gap-1.5">
                                                <AvailChip avail={f.avail} /> {t(f.label)}
                                            </li>
                                        ))}
                                    </ul>
                                </li>
                            ))}
                        </ol>
                        <p className="mt-6 flex items-center gap-3 rounded-xl border border-teal-200 bg-teal-50/60 px-4 py-3 text-sm dark:border-teal-900 dark:bg-teal-950/40">
                            <MarieAvatar size={28} />
                            <span>
                                <strong>{t('Marie, across the whole journey:')}</strong>{' '}
                                {t('AI suggests. The radiologist decides. The technologist verifies and executes. The patient stays at the center.')}
                            </span>
                        </p>
                    </section>

                    {/* Built to connect, not replace: an orchestration layer over existing systems (no live vendor integration is claimed) */}
                    <section aria-labelledby="connect-heading">
                        <h2 id="connect-heading" className={h2}>
                            {t('Built to connect, not replace')}
                        </h2>
                        <p className="text-muted-foreground mt-1 max-w-3xl text-sm">
                            {t(
                                'RadCentria connects existing clinical workflows rather than requiring healthcare organizations to replace their systems.',
                            )}
                        </p>
                        <div className="mt-5 grid gap-4 lg:grid-cols-[1.4fr_1fr]">
                            <figure className="bg-card min-w-0 rounded-2xl border p-4 sm:p-5">
                                <figcaption className="sr-only">
                                    {t(
                                        'Diagram: existing institutional systems above, RadCentria as the coordination layer in the middle, and the patient and care team below.',
                                    )}
                                </figcaption>
                                <p className="text-muted-foreground text-xs font-semibold">{t('Existing institutional systems')}</p>
                                <ul className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-5">
                                    {SYSTEMS.map((sys) => (
                                        <li
                                            key={sys.title}
                                            className={`min-w-0 rounded-lg border p-2.5 text-sm break-words ${sys.avail === 'now' ? 'border-teal-600/60' : 'border-dashed'}`}
                                        >
                                            <p className="font-semibold">{t(sys.title)}</p>
                                            <p className="text-muted-foreground text-xs">{t(sys.body)}</p>
                                            <p className="mt-1.5">
                                                <AvailChip
                                                    avail={sys.avail}
                                                    label={sys.avail === 'now' ? t('Read-only, available') : t('Interface planned')}
                                                />
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                                <div aria-hidden className="flex justify-center">
                                    <span className="h-5 border-l-2 border-dashed border-teal-600/50" />
                                </div>
                                <div className="bg-brand-navy flex items-center gap-3 rounded-xl p-3.5 text-white sm:p-4">
                                    <AppLogoIcon className="size-8 shrink-0 text-teal-300" />
                                    <div className="min-w-0">
                                        <p className="font-semibold">
                                            {name} · {t('Intelligent orchestration layer')}
                                        </p>
                                        <p className="text-sm text-white/80">
                                            {t(
                                                'One shared case, the next step for each role, safety gates that wait for a human decision, and a full audit trail.',
                                            )}
                                        </p>
                                    </div>
                                </div>
                                <div aria-hidden className="flex justify-center">
                                    <span className="h-5 border-l-2 border-teal-600/50" />
                                </div>
                                <p className="text-muted-foreground text-xs font-semibold">{t('Patient and care team')}</p>
                                <ul className="mt-2 flex flex-wrap gap-1.5 text-xs">
                                    {[t('Patients'), t('Nurses'), t('Technologists'), t('Radiologists'), t('Requesting physicians')].map((who) => (
                                        <li
                                            key={who}
                                            className="rounded-full bg-teal-50 px-2.5 py-1 font-medium text-teal-900 dark:bg-teal-950 dark:text-teal-100"
                                        >
                                            {who}
                                        </li>
                                    ))}
                                </ul>
                            </figure>
                            <div className="bg-card min-w-0 rounded-2xl border p-4 sm:p-5">
                                <h3 className="font-semibold">{t('Interoperability standards')}</h3>
                                {STANDARDS.map((g) => (
                                    <div key={g.title} className="mt-3">
                                        <p className="flex flex-wrap items-center gap-1.5 text-sm font-semibold">
                                            <AvailChip avail={g.avail} /> {t(g.title)}
                                        </p>
                                        <ul className="text-muted-foreground mt-1 list-disc space-y-0.5 pl-5 text-sm">
                                            {g.items.map((item) => (
                                                <li key={item.label}>{t(item.label)}</li>
                                            ))}
                                        </ul>
                                    </div>
                                ))}
                                <p className="text-muted-foreground mt-4 text-xs">
                                    {t(
                                        'In this demo, communications between patients, nurses, technologists, radiologists and requesting physicians happen inside the platform to demonstrate the integrated workflow; in a future institutional deployment, they could be integrated with existing systems through appropriate interfaces, institutional authorization and technical validation.',
                                    )}
                                </p>
                                <p className="text-muted-foreground mt-2 text-xs">
                                    {t('Epic is named only as an example of an EHR: there is no active integration or partnership with any vendor.')}
                                </p>
                            </div>
                        </div>
                    </section>

                    {/* Value by profile */}
                    <section aria-labelledby="value-heading">
                        <h2 id="value-heading" className={h2}>
                            {t('What each person gets')}
                        </h2>
                        <ul className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            {[
                                ['Patient', 'Understands the exam, prepares at home and follows every step in plain language.'],
                                ['Nursing', 'Organized, verifiable answers with provenance; unknowns are visible, never hidden.'],
                                [
                                    'Technologist',
                                    'The protocol authorized by the radiologist, its safety requirements and what is still blocked, before the patient is on the table.',
                                ],
                                [
                                    'Radiologist',
                                    "Marie's protocol recommendation ready for review, structured context and open findings to decide explicitly.",
                                ],
                                ['Requesting physician', 'Questions about the order and clinician-approved follow-up communication (demo inbox).'],
                                [
                                    'Institution',
                                    'Its own protocol catalog, logistics and review settings, policy versions per case and a full audit trail.',
                                ],
                            ].map(([who, what]) => (
                                <li key={who} className="bg-card rounded-xl border p-4">
                                    <h3 className="font-semibold">{t(who)}</h3>
                                    <p className="text-muted-foreground mt-1 text-sm">{t(what)}</p>
                                </li>
                            ))}
                        </ul>
                    </section>

                    {/* 4. Meet Marie */}
                    <section aria-labelledby="marie-heading" className="bg-card grid gap-6 rounded-2xl border p-6 sm:grid-cols-[auto_1fr] sm:p-8">
                        <MarieAvatar size={72} />
                        <div>
                            <h2 id="marie-heading" className={h2}>
                                {t('Meet Marie')}
                            </h2>
                            <p className="mt-2">
                                {t(
                                    'One AI assistant across the whole journey, adapted to each person: plain guidance for patients, screening support for nurses, protocol context for technologists, evidence for radiologists and follow-up drafts after the report.',
                                )}
                            </p>
                            <p className="mt-2 font-medium">
                                {t(
                                    'Marie never replaces human clinical decisions: she never clears, approves, signs or decides, and every answer shows where it came from.',
                                )}
                            </p>
                            <p className="text-muted-foreground mt-2 text-sm">
                                {t('Named in tribute to Marie Skłodowska-Curie. Marie is software, not a person or a clinician.')}
                            </p>
                        </div>
                    </section>

                    {/* 5. Live demo: one fictitious institution, one workflow */}
                    {demoMode && institutions.length > 0 && (
                        <section id="demo" aria-labelledby="demo-heading" className="scroll-mt-6">
                            <h2 id="demo-heading" className={h2}>
                                {t('Try the live demo')}
                            </h2>
                            <p className="text-muted-foreground mt-2 max-w-3xl text-sm">
                                {t(
                                    'RadCentria Medical Center is a fictitious institution with synthetic patients. Everyone follows the same RadCentria workflow: patient-centered, radiologist-led, AI-assisted.',
                                )}
                            </p>
                            <p className="text-muted-foreground mt-1 text-sm">
                                {t(
                                    'Try it in 3 minutes: start a private sandbox case (you become the patient) and follow the guide. No sign-up; permissions are enforced on the server.',
                                )}
                            </p>
                            <div className="mt-4">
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
                                <div className="mt-3 grid gap-6 lg:grid-cols-2">
                                    {institutions.map((inst) => (
                                        <div key={inst.id} className="min-w-0 rounded-lg border">
                                            <div className="border-b p-4">
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <div className="min-w-0">
                                                        <h3 className="font-semibold">{inst.name}</h3>
                                                        <p className="text-muted-foreground text-xs">
                                                            {t('Fictitious institution · synthetic data')}
                                                        </p>
                                                    </div>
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
                            </div>
                        </section>
                    )}

                    {/* 6. Core capabilities */}
                    <section aria-labelledby="cap-heading">
                        <h2 id="cap-heading" className={h2}>
                            {t('Core capabilities')}
                        </h2>
                        <ul className="mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            {CAPABILITIES.map((c) => (
                                <li key={c.title} className="bg-card rounded-xl border p-4">
                                    <c.icon className="text-brand-teal size-5 dark:text-teal-300" aria-hidden />
                                    <h3 className="mt-2 font-semibold">{t(c.title)}</h3>
                                    <p className="text-muted-foreground mt-1 text-sm">{t(c.body)}</p>
                                </li>
                            ))}
                        </ul>
                    </section>

                    {/* 7. Evidence & transparency + 8. Meet the creators */}
                    <div className="grid gap-6 lg:grid-cols-2">
                        <section aria-labelledby="ev-heading" className="rounded-2xl border-2 border-amber-400 p-6">
                            <h2 id="ev-heading" className="flex items-center gap-2 text-xl font-semibold">
                                <BookOpen className="size-5" aria-hidden /> {t('Evidence & transparency')}
                            </h2>
                            <ul className="mt-3 space-y-2 text-sm">
                                <li>
                                    <a
                                        href={`${repositoryUrl}#test-results-real-runs-2026-12-01-sprint-50`}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="text-brand-teal font-medium underline dark:text-teal-300"
                                    >
                                        {t('Technical evidence: real test results')}
                                    </a>
                                </li>
                                <li>
                                    <a
                                        href={`${repositoryUrl}#known-limitations`}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="text-brand-teal font-medium underline dark:text-teal-300"
                                    >
                                        {t('Known limitations')}
                                    </a>
                                </li>
                                <li>
                                    <Link href={route('about')} className="text-brand-teal font-medium underline dark:text-teal-300">
                                        {t('What is implemented, experimental or planned')}
                                    </Link>
                                </li>
                            </ul>
                            <p className="text-muted-foreground mt-3 text-xs">
                                {t(
                                    'Research prototype with synthetic data. Not a medical device; not clinically validated. Clinical rules and content are DRAFT until reviewed.',
                                )}
                            </p>
                            <p className="text-muted-foreground mt-1 text-xs">
                                {t('Version')} {release.version}
                                {release.commit && (
                                    <>
                                        {' '}
                                        · {t('commit')} <code>{release.commit.slice(0, 12)}</code>
                                    </>
                                )}
                            </p>
                        </section>

                        <section aria-labelledby="creators-heading" className="bg-card rounded-2xl border p-6">
                            <h2 id="creators-heading" className="flex items-center gap-2 text-xl font-semibold">
                                <Stethoscope className="size-5" aria-hidden /> {t('Meet the Creators')}
                            </h2>
                            <ul className="mt-3 grid gap-3 sm:grid-cols-2">
                                {CREATORS.map((c) => (
                                    <li key={c.name} className="flex items-start gap-3">
                                        <span
                                            aria-hidden
                                            className="bg-brand-navy flex size-11 shrink-0 items-center justify-center rounded-full text-sm font-semibold text-white"
                                        >
                                            {c.initials}
                                        </span>
                                        <span>
                                            <span className="block text-sm font-semibold">
                                                {c.name}, {c.credentials}
                                            </span>
                                            <span className="text-muted-foreground block text-xs">{t(c.roles)}</span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                            <Link
                                href={route('about')}
                                className="text-brand-teal mt-4 inline-flex items-center gap-1 text-sm font-medium underline dark:text-teal-300"
                            >
                                {t('About RadCentria')} <ArrowRight className="size-4" aria-hidden />
                            </Link>
                        </section>
                    </div>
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
