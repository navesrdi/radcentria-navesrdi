import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import AppLogoIcon from './app-logo-icon';

import { t } from '@/lib/i18n';
export default function AppLogo() {
    const { name } = usePage<SharedData>().props;

    return (
        <>
            <div className="bg-brand-navy flex aspect-square size-8 items-center justify-center rounded-md text-teal-300">
                <AppLogoIcon className="size-6" />
            </div>
            <div className="ml-1 grid flex-1 text-left text-sm">
                <span className="mb-0.5 truncate leading-none font-semibold">{name}</span>
                <span className="text-muted-foreground truncate text-[11px] leading-none">{t('Intelligence at the Center of Imaging Care')}</span>
            </div>
        </>
    );
}
