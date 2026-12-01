import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { resetPreferences, setPreferences, usePreferences, type Appearance, type TextSize } from '@/hooks/use-appearance';
import { LOCALES, switchLocale, useLocale, useT, type Locale } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Accessibility, Languages, Monitor, Moon, RotateCcw, Sun } from 'lucide-react';
import { useId, useState } from 'react';

/** Language selector with native names. Per visitor; never changes clinical data or the journey state. */
export function LanguageSelect({
    className,
    tone = 'default',
    showLabel = false,
}: {
    className?: string;
    tone?: 'default' | 'onDark';
    showLabel?: boolean;
}) {
    const t = useT();
    const locale = useLocale();
    const id = useId();
    return (
        <span className={cn('inline-flex items-center gap-1.5', className)}>
            <Languages className={cn('size-4 shrink-0', tone === 'onDark' ? 'text-white/80' : 'text-muted-foreground')} aria-hidden />
            <label htmlFor={id} className={showLabel ? 'text-sm font-medium' : 'sr-only'}>
                {t('Language')}
            </label>
            <select
                id={id}
                value={locale}
                onChange={(e) => void switchLocale(e.target.value as Locale)}
                className={cn(
                    'h-8 rounded-md border px-1.5 text-sm',
                    tone === 'onDark'
                        ? 'border-white/30 bg-white/10 text-white [&>option]:bg-white [&>option]:text-neutral-900'
                        : 'border-input bg-background [&>option]:bg-background [&>option]:text-foreground',
                )}
            >
                {LOCALES.map((l) => (
                    <option key={l.code} value={l.code} lang={l.code}>
                        {l.native}
                    </option>
                ))}
            </select>
        </span>
    );
}

function Choice<T extends string>({
    legend,
    value,
    options,
    onChange,
}: {
    legend: string;
    value: T;
    options: { value: T; label: string; icon?: typeof Sun }[];
    onChange: (v: T) => void;
}) {
    const name = useId();
    return (
        <fieldset>
            <legend className="mb-1.5 text-sm font-medium">{legend}</legend>
            <div className="flex flex-wrap gap-2">
                {options.map((o) => {
                    const Icon = o.icon;
                    const checked = value === o.value;
                    return (
                        <label
                            key={o.value}
                            className={cn(
                                'flex cursor-pointer items-center gap-1.5 rounded-md border px-3 py-2 text-sm has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2',
                                checked
                                    ? 'border-brand-teal bg-teal-50 font-semibold text-teal-900 dark:bg-teal-950 dark:text-teal-100'
                                    : 'bg-background',
                            )}
                        >
                            <input
                                type="radio"
                                name={name}
                                value={o.value}
                                checked={checked}
                                onChange={() => onChange(o.value)}
                                className="sr-only"
                            />
                            {Icon && <Icon className="size-4" aria-hidden />}
                            {o.label}
                            {checked && <span className="sr-only">({legend})</span>}
                        </label>
                    );
                })}
            </div>
        </fieldset>
    );
}

/** The Accessibility & Appearance controls (dialog body and settings page). Stored per browser only. */
export function PreferencesForm() {
    const t = useT();
    const p = usePreferences();
    const [announce, setAnnounce] = useState('');
    const update = (patch: Parameters<typeof setPreferences>[0]) => {
        setPreferences(patch);
        setAnnounce(t('Preference saved.'));
    };

    return (
        <div className="space-y-5">
            <LanguageSelect showLabel />
            <Choice<Appearance>
                legend={t('Theme')}
                value={p.theme}
                onChange={(theme) => update({ theme })}
                options={[
                    { value: 'light', label: t('Light'), icon: Sun },
                    { value: 'dark', label: t('Dark'), icon: Moon },
                    { value: 'system', label: t('System'), icon: Monitor },
                ]}
            />
            <Choice<TextSize>
                legend={t('Text size')}
                value={p.textSize}
                onChange={(textSize) => update({ textSize })}
                options={[
                    { value: 'standard', label: t('Standard') },
                    { value: 'large', label: t('Large') },
                    { value: 'xlarge', label: t('Extra large') },
                ]}
            />
            <div className="space-y-3">
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        className="mt-0.5 size-4"
                        checked={p.highContrast}
                        onChange={(e) => update({ highContrast: e.target.checked })}
                    />
                    <span>
                        <span className="font-medium">{t('High contrast')}</span>
                        <span className="text-muted-foreground block text-xs">
                            {t('Stronger text, borders and focus outlines; links are underlined.')}
                        </span>
                    </span>
                </label>
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        className="mt-0.5 size-4"
                        checked={p.reduceMotion}
                        onChange={(e) => update({ reduceMotion: e.target.checked })}
                    />
                    <span>
                        <span className="font-medium">{t('Reduce motion')}</span>
                        <span className="text-muted-foreground block text-xs">{t('Turns off animations and transitions.')}</span>
                    </span>
                </label>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-2 border-t pt-3">
                <button
                    type="button"
                    onClick={() => {
                        resetPreferences();
                        setAnnounce(t('Default preferences restored.'));
                    }}
                    className="inline-flex items-center gap-1.5 rounded-md border px-3 py-1.5 text-sm"
                >
                    <RotateCcw className="size-4" aria-hidden /> {t('Restore default preferences')}
                </button>
                <p className="text-muted-foreground text-xs">{t('Saved on this device only. Clinical data and workflow are not affected.')}</p>
            </div>
            <p className="sr-live" role="status" aria-live="polite">
                {announce}
            </p>
        </div>
    );
}

/** Header button that opens the Accessibility & Appearance dialog (focus is trapped and restored; Escape closes). */
export function AccessibilityButton({ tone = 'default', compact = false }: { tone?: 'default' | 'onDark'; compact?: boolean }) {
    const t = useT();
    return (
        <Dialog>
            <DialogTrigger asChild>
                <button
                    type="button"
                    className={cn(
                        'inline-flex h-8 items-center gap-1.5 rounded-md border px-2 text-sm font-medium',
                        tone === 'onDark' ? 'border-white/30 text-white hover:bg-white/10' : 'hover:bg-accent bg-background',
                    )}
                    aria-label={t('Accessibility & Appearance')}
                >
                    <Accessibility className="size-4" aria-hidden />
                    {!compact && <span className="hidden sm:inline">{t('Accessibility & Appearance')}</span>}
                </button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('Accessibility & Appearance')}</DialogTitle>
                    <DialogDescription>{t('Adjust language, theme, text size, contrast and motion.')}</DialogDescription>
                </DialogHeader>
                <PreferencesForm />
            </DialogContent>
        </Dialog>
    );
}
