import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { BookOpenCheck, ClipboardList, DatabaseZap, FileSignature, Folder, Home, QrCode, ScrollText, Settings2 } from 'lucide-react';
import AppLogo from './app-logo';

const footerNavItems: NavItem[] = [{ title: 'Project repository', url: 'https://github.com/navesrdi/radcentria-navesrdi', icon: Folder }];

function navFor(role: string, aftersignEnabled: boolean): NavItem[] {
    if (role === 'admin') {
        return [{ title: 'Institution settings & audit', url: '/admin', icon: Settings2 }];
    }
    if (role === 'patient') {
        return [{ title: 'My exam', url: '/my', icon: Home }];
    }
    const items: NavItem[] = [{ title: 'Worklist', url: '/worklist', icon: ClipboardList }];
    if (role === 'nurse' || role === 'technologist') {
        items.push({ title: 'Scan Imaging Passport', url: '/passport/scan', icon: QrCode });
    }
    if (role === 'nurse') {
        items.push({ title: 'Import from SIIM FHIR', url: '/fhir', icon: DatabaseZap });
    }
    if ((role === 'radiologist' || role === 'nurse') && aftersignEnabled) {
        items.push({ title: 'AfterSign follow-up', url: '/aftersign', icon: FileSignature });
    }
    items.push({ title: 'Protocols', url: '/protocols', icon: ScrollText }, { title: 'Evidence & rules', url: '/evidence', icon: BookOpenCheck });
    return items;
}

export function AppSidebar() {
    const { auth, aftersignEnabled } = usePage<SharedData & { aftersignEnabled?: boolean }>().props;

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href="/dashboard" prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                {auth.user && (
                    <div className="px-2 pt-1 text-xs group-data-[collapsible=icon]:hidden">
                        <p className="text-sidebar-foreground font-medium">{auth.user.roleLabel}</p>
                        <p className="text-muted-foreground truncate">{auth.user.institution}</p>
                    </div>
                )}
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={navFor(auth.user?.role ?? '', !!aftersignEnabled)} />
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
