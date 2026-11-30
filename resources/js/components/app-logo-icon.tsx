import { SVGAttributes } from 'react';

/**
 * Original RadCentria mark: a central point (the shared case) connected to four care-team nodes.
 */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg viewBox="0 0 40 40" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" {...props}>
            <g stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" fill="none" opacity="0.55">
                <line x1="20" y1="20" x2="20" y2="5.5" />
                <line x1="20" y1="20" x2="34.5" y2="20" />
                <line x1="20" y1="20" x2="20" y2="34.5" />
                <line x1="20" y1="20" x2="5.5" y2="20" />
            </g>
            <circle cx="20" cy="20" r="14.5" stroke="currentColor" strokeWidth="1.6" fill="none" opacity="0.3" />
            <g fill="currentColor" stroke="none">
                <circle cx="20" cy="5.5" r="3.4" />
                <circle cx="34.5" cy="20" r="3.4" />
                <circle cx="20" cy="34.5" r="3.4" />
                <circle cx="5.5" cy="20" r="3.4" />
                <circle cx="20" cy="20" r="6" />
            </g>
        </svg>
    );
}
