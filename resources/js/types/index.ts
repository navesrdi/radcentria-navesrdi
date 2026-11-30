import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
}

export interface SharedData {
    name: string;
    tagline: string;
    banner: string;
    demoMode: boolean;
    auth: Auth;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    title?: string | null;
    email_verified_at: string | null;
    role: Role;
    roleLabel: string;
    institution: string | null;
    isDemo: boolean;
    [key: string]: unknown; // This allows for additional properties...
}

export type Role = 'patient' | 'nurse' | 'technologist' | 'radiologist' | 'admin';
