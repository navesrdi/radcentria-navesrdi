import { type Role } from '@/types';
import { HeartPulse, type LucideIcon, ScanLine, Settings2, Stethoscope, UserRound } from 'lucide-react';

/** Blurbs are English source keys: render them with t(). */
export const roleMeta: Record<Role, { icon: LucideIcon; blurb: string }> = {
    patient: { icon: UserRound, blurb: 'Pre-screening, Imaging Passport, journey tracker' },
    nurse: { icon: HeartPulse, blurb: 'Redeem passport, validate facts with provenance' },
    technologist: { icon: ScanLine, blurb: 'Protocol card, technical questions, exceptions' },
    radiologist: { icon: Stethoscope, blurb: 'Context, sources, documented decision' },
    admin: { icon: Settings2, blurb: 'Workflow preset, toggles, audit log' },
};
