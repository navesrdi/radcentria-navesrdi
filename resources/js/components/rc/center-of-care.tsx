import { useT } from '@/lib/i18n';
import { useId } from 'react';

/**
 * "Center of Care" (original SVG, no external images): the patient at the center; nursing, technologist and
 * radiologist around them, the radiologist marked as the clinical decision-maker; Marie as a dashed ring that
 * crosses the whole journey; AfterSign as the arc that continues care after the report. Colors come from the
 * theme (currentColor + CSS variables), so it works in light, dark and high-contrast modes. The only motion is a
 * slow ring rotation, disabled for reduced motion. A text alternative lists the same relationships.
 */
/** Font size and, only when needed, a length cap so a label always fits its shape in every language (no truncation). */
function fit(label: string, maxWidth: number, base: number): { style: { fontSize: string }; textLength?: number; lengthAdjust?: 'spacingAndGlyphs' } {
    const size = label.length > 10 ? base - 1.5 : base;
    const estimate = label.length * size * 0.6;
    return estimate > maxWidth
        ? { style: { fontSize: `${size}px` }, textLength: maxWidth, lengthAdjust: 'spacingAndGlyphs' }
        : { style: { fontSize: `${size}px` } };
}

export function CenterOfCare({ className }: { className?: string }) {
    const t = useT();
    const id = useId().replace(/:/g, '');
    const nodes = [
        { x: 200, y: 62, label: t('Nursing'), sub: t('verifies and screens') },
        { x: 334, y: 262, label: t('Radiologist'), sub: t('decides'), lead: true },
        { x: 66, y: 262, label: t('Technologist'), sub: t('verifies and acquires') },
    ];
    const requester = { x: 70, y: 96, label: t('Requesting physician'), sub: t('orders · receives results') };
    return (
        <figure className={className}>
            <svg viewBox="0 0 400 400" role="img" aria-labelledby={`${id}-t ${id}-d`} className="h-auto w-full">
                <title id={`${id}-t`}>{t('Center of Care')}</title>
                <desc id={`${id}-d`}>
                    {t(
                        'The patient is at the center. Nursing, the technologist and the radiologist surround the patient; the radiologist makes the clinical decisions. Marie is a ring that assists every role across the journey. AfterSign continues care after the report.',
                    )}
                </desc>
                <defs>
                    <radialGradient id={`${id}-g`} cx="50%" cy="50%" r="50%">
                        <stop offset="0%" stopColor="var(--color-brand-teal, #0f766e)" stopOpacity="0.28" />
                        <stop offset="100%" stopColor="var(--color-brand-teal, #0f766e)" stopOpacity="0" />
                    </radialGradient>
                </defs>
                <circle cx="200" cy="200" r="190" fill={`url(#${id}-g)`} />
                {/* Marie: dashed ring across the journey */}
                <g className="center-ring" style={{ transformOrigin: '200px 200px' }}>
                    <circle cx="200" cy="200" r="150" fill="none" stroke="currentColor" strokeOpacity="0.55" strokeWidth="2" strokeDasharray="6 9" />
                </g>
                {/* AfterSign: continuity arc after the report */}
                <path
                    d="M 330 320 A 175 175 0 0 1 70 320"
                    fill="none"
                    stroke="var(--color-brand-teal, #0f766e)"
                    strokeWidth="5"
                    strokeLinecap="round"
                />
                <path
                    d="M 78 312 l -10 8 l 12 3"
                    fill="none"
                    stroke="var(--color-brand-teal, #0f766e)"
                    strokeWidth="4"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                />
                <text x="200" y="372" textAnchor="middle" className="fill-current text-[13px] font-semibold">
                    AfterSign · {t('care continues after the report')}
                </text>
                {/* Links to the patient */}
                {nodes.map((n) => (
                    <line key={n.label} x1="200" y1="200" x2={n.x} y2={n.y} stroke="currentColor" strokeOpacity="0.35" strokeWidth="2" />
                ))}
                {/* Team */}
                {nodes.map((n) => (
                    <g key={n.label}>
                        <circle
                            cx={n.x}
                            cy={n.y}
                            r={n.lead ? 36 : 34}
                            fill={n.lead ? '#ffffff' : 'var(--color-brand-navy, #0b1f33)'}
                            stroke={n.lead ? 'var(--color-brand-teal, #0f766e)' : 'currentColor'}
                            strokeWidth={n.lead ? 4 : 2}
                        />
                        <text
                            x={n.x}
                            y={n.y + 4}
                            textAnchor="middle"
                            className="font-semibold"
                            fill={n.lead ? 'var(--color-brand-navy, #0b1f33)' : '#ffffff'}
                            {...fit(n.label, (n.lead ? 36 : 34) * 2 - 10, 11)}
                        >
                            {n.label}
                        </text>
                        <text x={n.x} y={n.y + (n.lead ? 52 : 50)} textAnchor="middle" className="fill-current opacity-80" {...fit(n.sub, 120, 11)}>
                            {n.sub}
                        </text>
                    </g>
                ))}
                {/* Requesting physician: originates the order and receives communications */}
                <line
                    x1="200"
                    y1="200"
                    x2={requester.x}
                    y2={requester.y}
                    stroke="currentColor"
                    strokeOpacity="0.35"
                    strokeWidth="2"
                    strokeDasharray="3 4"
                />
                <rect
                    x={requester.x - 62}
                    y={requester.y - 14}
                    width="124"
                    height="28"
                    rx="8"
                    fill="var(--color-brand-navy, #0b1f33)"
                    stroke="currentColor"
                    strokeWidth="1.5"
                />
                <text
                    x={requester.x}
                    y={requester.y + 4}
                    textAnchor="middle"
                    className="font-semibold"
                    fill="#ffffff"
                    {...fit(requester.label, 112, 10.5)}
                >
                    {requester.label}
                </text>
                <text x={requester.x} y={requester.y + 28} textAnchor="middle" className="fill-current text-[10px] opacity-80">
                    {requester.sub}
                </text>
                {/* Patient at the center */}
                <circle cx="200" cy="200" r="46" fill="var(--color-brand-teal, #0f766e)" />
                <text x="200" y="205" textAnchor="middle" className="fill-white text-[15px] font-bold">
                    {t('Patient')}
                </text>
                {/* Marie badge on the ring */}
                <g>
                    <rect
                        x="268"
                        y="78"
                        width="78"
                        height="26"
                        rx="13"
                        fill="var(--color-brand-navy, #0b1f33)"
                        stroke="currentColor"
                        strokeWidth="1.5"
                        strokeDasharray="4 3"
                    />
                    <text x="307" y="95" textAnchor="middle" className="fill-current text-[12px] font-semibold">
                        Marie
                    </text>
                </g>
            </svg>
            <figcaption className="sr-only">{t('Center of Care')}</figcaption>
        </figure>
    );
}
