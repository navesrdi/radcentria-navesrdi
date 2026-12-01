import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { AccessibilityButton, LanguageSelect } from '@/components/rc/preferences';
import { CREATORS, FEATURES, JOURNEY, PILLARS, PROJECT, type FeatureStatus } from '@/content/about';
import { useT } from '@/lib/i18n';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight, CheckCircle2, Clock3, ExternalLink, FlaskConical, HeartHandshake, Network, ShieldCheck, Sparkles } from 'lucide-react';

interface Props {
    repositoryUrl: string;
    release: { version: string; commit: string | null; date: string | null; dateKind: string | null };
    [key: string]: unknown;
}

const STATUS: Record<FeatureStatus, { label: string; icon: typeof CheckCircle2; cls: string }> = {
    implemented: { label: 'Implemented', icon: CheckCircle2, cls: 'bg-teal-50 text-teal-900 ring-teal-400 dark:bg-teal-950 dark:text-teal-100' },
    experimental: {
        label: 'Experimental',
        icon: FlaskConical,
        cls: 'bg-amber-50 text-amber-950 ring-amber-400 dark:bg-amber-950 dark:text-amber-50',
    },
    planned: { label: 'Planned', icon: Clock3, cls: 'bg-neutral-100 text-neutral-800 ring-neutral-300 dark:bg-neutral-800 dark:text-neutral-100' },
};

function StatusChip({ status }: { status: FeatureStatus }) {
    const t = useT();
    const s = STATUS[status];
    const Icon = s.icon;
    return (
        <span className={`inline-flex shrink-0 items-center gap-1 rounded px-1.5 py-0.5 text-[11px] font-semibold ring-1 ${s.cls}`}>
            <Icon className="size-3" aria-hidden /> {t(s.label)}
        </span>
    );
}

const pillarIcons = [HeartHandshake, ShieldCheck, Sparkles, Network];

/** Public "About RadCentria" page (Sprint 5): team, vision, what is implemented, experimental or planned. */
export default function About() {
    const t = useT();
    const { repositoryUrl, release } = usePage<Props>().props;
    return (
        <div className="bg-background min-h-screen">
            <Head title={t('About RadCentria')} />
            <DemoBanner />
            <header className="bg-brand-navy text-white">
                <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-6">
                    <Link href="/" className="flex items-center gap-2 font-semibold">
                        <AppLogoIcon className="size-6 text-teal-300" /> RadCentria
                    </Link>
                    <div className="flex items-center gap-2">
                        <LanguageSelect tone="onDark" />
                        <AccessibilityButton tone="onDark" compact />
                    </div>
                </div>
            </header>
            <main id="main" className="mx-auto max-w-6xl space-y-12 px-4 py-10 sm:px-6">
                <section aria-labelledby="about-h" className="max-w-3xl">
                    <p className="text-brand-teal text-sm font-semibold dark:text-teal-300">{t(PROJECT.tagline)}</p>
                    <h1 id="about-h" className="mt-2 text-3xl font-bold tracking-tight sm:text-4xl">
                        {t(PROJECT.headline)}
                    </h1>
                    <p className="mt-4 text-base">
                        {t(
                            'RadCentria was created by Brazilian radiologists with a shared vision: to bring patients, healthcare professionals, and evidence-based intelligence together throughout the imaging care journey.',
                        )}
                    </p>
                    <p className="mt-3 text-base">
                        {t(
                            'Our goal is to make imaging care more connected, accessible, and patient-centered while preserving the essential role of healthcare professionals in clinical decision-making.',
                        )}
                    </p>
                    <p className="text-muted-foreground mt-3 text-sm">
                        {t(PROJECT.team)} · {t(PROJECT.event)}
                    </p>
                    <div className="mt-5 flex flex-wrap gap-2">
                        <Link
                            href="/"
                            className="bg-brand-navy inline-flex min-h-11 items-center gap-1.5 rounded-md px-4 text-sm font-medium text-white"
                        >
                            {t('Try the demo')} <ArrowRight className="size-4" aria-hidden />
                        </Link>
                        <a
                            href={repositoryUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex min-h-11 items-center gap-1.5 rounded-md border px-4 text-sm font-medium"
                        >
                            <ExternalLink className="size-4" aria-hidden /> {t('GitHub repository')}
                            <span className="sr-only"> {t('(opens in a new tab)')}</span>
                        </a>
                    </div>
                </section>

                <section aria-labelledby="creators-h">
                    <h2 id="creators-h" className="text-2xl font-semibold">
                        {t('Meet the Creators')}
                    </h2>
                    <div className="mt-4 grid gap-4 md:grid-cols-2">
                        {CREATORS.map((c) => (
                            <article
                                key={c.name}
                                className="bg-card flex flex-col gap-4 rounded-xl border p-5 sm:flex-row"
                                aria-labelledby={`cr-${c.initials}`}
                            >
                                {c.photo ? (
                                    <img src={c.photo} alt={c.name} className="size-24 shrink-0 rounded-full object-cover" />
                                ) : (
                                    <div
                                        aria-hidden
                                        className="bg-brand-navy flex size-24 shrink-0 items-center justify-center rounded-full text-2xl font-semibold text-white"
                                    >
                                        {c.initials}
                                    </div>
                                )}
                                <div className="min-w-0">
                                    <h3 id={`cr-${c.initials}`} className="text-lg font-semibold">
                                        {c.name}, {c.credentials}
                                    </h3>
                                    <p className="text-brand-teal text-sm font-medium dark:text-teal-300">{t(c.roles)}</p>
                                    <p className="mt-2 text-sm">{t(c.bio)}</p>
                                    <p className="text-muted-foreground mt-2 text-xs">
                                        <span className="font-medium">{t('Areas of interest:')}</span> {c.interests.map((i) => t(i)).join(' · ')}
                                    </p>
                                    {c.background && (
                                        <p className="text-muted-foreground mt-1 text-xs">
                                            <span className="font-medium">{t('Academic background:')}</span> {t(c.background)}
                                        </p>
                                    )}
                                </div>
                            </article>
                        ))}
                    </div>
                </section>

                <section aria-labelledby="vision-h">
                    <h2 id="vision-h" className="text-2xl font-semibold">
                        {t('Our vision')}
                    </h2>
                    <div className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {PILLARS.map((p, i) => {
                            const Icon = pillarIcons[i];
                            return (
                                <div key={p.title} className="bg-card rounded-xl border p-4">
                                    <Icon className="text-brand-teal size-6 dark:text-teal-300" aria-hidden />
                                    <h3 className="mt-2 font-semibold">{t(p.title)}</h3>
                                    <p className="text-muted-foreground mt-1 text-sm">{t(p.text)}</p>
                                </div>
                            );
                        })}
                    </div>
                </section>

                <section aria-labelledby="journey-h">
                    <h2 id="journey-h" className="text-2xl font-semibold">
                        {t('One patient. One journey. One connected care team.')}
                    </h2>
                    <ol className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {JOURNEY.map((j, i) => (
                            <li key={j.stage} className="bg-card rounded-xl border p-4">
                                <div className="flex items-start justify-between gap-2">
                                    <h3 className="font-semibold">
                                        {i + 1}. {t(j.stage)}
                                    </h3>
                                    <StatusChip status={j.status} />
                                </div>
                                <p className="text-muted-foreground mt-1 text-sm">{t(j.text)}</p>
                            </li>
                        ))}
                    </ol>
                </section>

                <section aria-labelledby="features-h">
                    <h2 id="features-h" className="text-2xl font-semibold">
                        {t('What the prototype does today')}
                    </h2>
                    <ul className="mt-4 grid gap-3 md:grid-cols-2">
                        {FEATURES.map((f) => (
                            <li key={f.name} className="bg-card rounded-xl border p-4">
                                <div className="flex items-start justify-between gap-2">
                                    <h3 className="font-semibold">{t(f.name)}</h3>
                                    <StatusChip status={f.status} />
                                </div>
                                <p className="text-muted-foreground mt-1 text-sm">{t(f.text)}</p>
                            </li>
                        ))}
                    </ul>
                </section>

                <section aria-labelledby="limits-h" className="rounded-xl border-2 border-amber-400 p-5">
                    <h2 id="limits-h" className="text-lg font-semibold">
                        {t('Prototype limitations')}
                    </h2>
                    <ul className="mt-2 ml-5 list-disc space-y-1 text-sm">
                        <li>
                            {t('Experimental research prototype built for a hackathon. Not a medical device and not validated for clinical use.')}
                        </li>
                        <li>{t('Synthetic data only. No real patient data is used or accepted.')}</li>
                        <li>{t('Clinical rules, translations and educational content are DRAFT until reviewed by qualified professionals.')}</li>
                        <li>{t('Human oversight is mandatory: the AI never approves, clears, signs or decides.')}</li>
                        <li>
                            {t(
                                'Participation in the RSNA 2026 Vibe Coding Hackathon does not imply endorsement by RSNA, USP, ACR or any other institution.',
                            )}
                        </li>
                    </ul>
                </section>

                <footer className="text-muted-foreground border-t pt-4 text-xs" aria-label={t('Version')}>
                    <p>
                        {t('Version')} {release.version}
                        {release.commit && (
                            <>
                                {' '}
                                · {t('commit')} <code data-testid="release-commit">{release.commit.slice(0, 12)}</code>
                            </>
                        )}
                        {release.date && (
                            <>
                                {' '}
                                · {release.dateKind === 'deployed' ? t('deployed') : t('built')} {release.date}
                            </>
                        )}
                    </p>
                </footer>
            </main>
        </div>
    );
}
