import AppLogoIcon from '@/components/app-logo-icon';
import { DemoBanner } from '@/components/demo-banner';
import { FlashMessages } from '@/components/rc/flash';
import { DemoGuide } from '@/components/rc/demo-guide';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { LogOut } from 'lucide-react';

/** Mobile-first patient layout: one column, plain language, one obvious next step. */
export default function PatientLayout({ children }: { children: React.ReactNode }) {
    const { auth, name } = usePage<SharedData>().props;
    return (
        <div className="bg-background min-h-screen">
            <DemoBanner />
            <header className="bg-brand-navy text-white">
                <div className="mx-auto flex max-w-xl items-center justify-between px-4 py-3">
                    <Link href="/my" className="flex items-center gap-2 font-semibold">
                        <AppLogoIcon className="size-6 text-teal-300" />
                        {name}
                    </Link>
                    <div className="flex items-center gap-3 text-sm">
                        <span className="hidden text-white/80 sm:inline">{auth.user?.name}</span>
                        <Link href={route('logout')} method="post" as="button" className="flex items-center gap-1 text-white/80 hover:text-white">
                            <LogOut className="size-4" aria-hidden /> Sign out
                        </Link>
                    </div>
                </div>
            </header>
            <main className="mx-auto max-w-xl space-y-4 px-4 py-4">
                <FlashMessages />
                {children}
            </main>
            <DemoGuide />
        </div>
    );
}
