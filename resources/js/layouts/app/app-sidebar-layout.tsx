import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { DemoBanner } from '@/components/demo-banner';
import { FlashMessages } from '@/components/rc/flash';
import { DemoGuide } from '@/components/rc/demo-guide';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { type BreadcrumbItem } from '@/types';

export default function AppSidebarLayout({ children, breadcrumbs = [] }: { children: React.ReactNode; breadcrumbs?: BreadcrumbItem[] }) {
    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar">
                <DemoBanner />
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <div className="px-4 pt-3 empty:hidden lg:px-6">
                    <FlashMessages />
                </div>
                {children}
                <DemoGuide />
            </AppContent>
        </AppShell>
    );
}
