import { useT } from '@/lib/i18n';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';

/**
 * Persistent disclaimer banner shown on every page.
 */
export function DemoBanner() {
    const { banner } = usePage<SharedData>().props;
    const t = useT();

    return (
        <div
            role="note"
            aria-label={t('Prototype disclaimer')}
            className="bg-brand-navy relative z-50 flex w-full items-center justify-center gap-2 px-3 py-1.5 text-center text-xs font-medium text-white sm:sticky sm:top-0"
        >
            <FlaskConical className="size-3.5 shrink-0 text-teal-300" aria-hidden="true" />
            <span className="min-w-0 break-words">{banner}</span>
        </div>
    );
}
