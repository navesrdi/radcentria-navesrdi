/**
 * About RadCentria — single, editable source for public team and project information (Sprint 5).
 * Text is written in English and translated through the shared dictionaries (lang/pt_BR.json, lang/es_419.json).
 * Photos: put files in public/images/team/ and set `photo` (e.g. '/images/team/guilherme.jpg'). Until then the cards
 * show initials. Never use photos fetched automatically from the internet. Add no unverified titles, affiliations,
 * metrics or research results here.
 */
export interface Creator {
    name: string;
    credentials: string;
    initials: string;
    photo: string | null;
    roles: string;
    bio: string;
    interests: string[];
    background?: string;
}

export const PROJECT = {
    product: 'RadCentria',
    tagline: 'Intelligence at the Center of Imaging Care.',
    headline: 'Built by radiologists. Designed for everyone.',
    team: 'RadCentria — Brazil (USP RP)',
    event: 'RSNA 2026 Vibe Coding Hackathon — Chicago, USA',
    liveDemo: 'https://radcentria.navesrdi.com',
};

// Listed alphabetically by first name; both creators have equal prominence and no hierarchy is implied.
export const CREATORS: Creator[] = [
    {
        name: 'Guilherme Naves de Lima Alves',
        credentials: 'MD, MSc',
        initials: 'GN',
        photo: null,
        roles: 'Radiologist · Researcher · Technology Developer',
        bio: 'Musculoskeletal radiologist and PhD candidate with postgraduate training in artificial intelligence, big data, and software development. His work brings together medical imaging, clinical research, and healthcare innovation.',
        interests: ['Medical Imaging', 'Artificial Intelligence', 'Software Development', 'Healthcare Innovation'],
    },
    {
        name: 'Victor Guerra Martins',
        credentials: 'MD, MSc',
        initials: 'VG',
        photo: null,
        roles: 'Radiologist · Researcher · Medical Educator',
        bio: "Radiologist and researcher with a master's degree in diagnostic imaging and research experience in artificial intelligence applied to brain MRI. Creator of Vida de Radiologista, with a focus on medical education and innovation in radiology.",
        interests: ['Medical Imaging', 'Artificial Intelligence', 'Medical Education', 'Healthcare Innovation'],
        background: 'University of São Paulo — Ribeirão Preto, Brazil.',
    },
];

export const PILLARS = [
    {
        title: 'Patient-centered care',
        text: 'One patient, one journey: plain language, three languages, accessibility settings, and one obvious next step.',
    },
    {
        title: 'Imaging safety',
        text: 'Deterministic safety rules for CT contrast and MRI implants. Unknown is never treated as "no", and only authorized people clear a patient.',
    },
    {
        title: 'Evidence-grounded intelligence',
        text: 'Marie explains and drafts using sources retrieved in each answer, shows where every answer came from, and can abstain.',
    },
    {
        title: 'Connected clinical workflows',
        text: 'Patients, nurses, technologists and radiologists share one versioned case, with institution-configurable workflows.',
    },
];

export type FeatureStatus = 'implemented' | 'experimental' | 'planned';

export const FEATURES: { name: string; status: FeatureStatus; text: string }[] = [
    {
        name: 'Marie',
        status: 'implemented',
        text: 'One AI assistant across the journey, adapted to each role; every answer labeled by origin; never decides.',
    },
    {
        name: 'Imaging Passport',
        status: 'implemented',
        text: 'Single-use handoff from the patient to the nursing desk, with an accessible code alternative to the QR.',
    },
    {
        name: 'Nursing verification',
        status: 'implemented',
        text: 'Every patient answer confirmed or corrected with provenance; originals preserved.',
    },
    {
        name: 'Technologist and radiologist workflows',
        status: 'implemented',
        text: 'Protocol selection or assignment, safety checks, escalations and explicit, versioned radiologist decisions.',
    },
    {
        name: 'MRI Safety Navigator',
        status: 'implemented',
        text: 'Structured, manual documentation and verification of implants and devices (DRAFT rules; no automated lookup).',
    },
    {
        name: 'AfterSign',
        status: 'implemented',
        text: 'From the signed report to approved communications and tracked follow-up, with mandatory human approval.',
    },
    {
        name: 'Institutional settings',
        status: 'implemented',
        text: 'One radiologist-led workflow; each institution sets its protocol catalog, review triggers and logistics. No setting can bypass radiologist authorization or a safety gate.',
    },
    {
        name: 'Interoperability (SIIM FHIR)',
        status: 'implemented',
        text: 'Read-only import from the SIIM hackathon FHIR server, labeled live or offline fixture.',
    },
    {
        name: 'Three languages and accessibility',
        status: 'implemented',
        text: 'English, Portuguese and Spanish; themes, text size, high contrast, reduced motion; automated accessibility checks.',
    },
    {
        name: 'Protocol Intelligence',
        status: 'experimental',
        text: 'Multimodality protocol library structure with DRAFT placeholders for MR, US and XR.',
    },
    {
        name: 'Gadolinium module',
        status: 'experimental',
        text: 'Every gadolinium order requires an explicit radiologist decision; no thresholds or doses are provided.',
    },
    {
        name: 'Licensed device-database integration',
        status: 'planned',
        text: 'Only with an officially authorized integration; today the Navigator links to sources and records what staff verified.',
    },
];

export const JOURNEY: { stage: string; status: FeatureStatus; text: string }[] = [
    { stage: 'Preparation', status: 'implemented', text: 'Step-by-step pre-screening in plain language, with Marie on demand.' },
    { stage: 'Screening', status: 'implemented', text: 'Nursing verification and deterministic CT contrast and MRI safety rules (DRAFT).' },
    { stage: 'Protocol', status: 'implemented', text: 'Institution protocol library; MR, US and XR protocols are DRAFT placeholders.' },
    { stage: 'Acquisition', status: 'experimental', text: 'Simulated in this prototype (no scanner connection).' },
    { stage: 'Report', status: 'implemented', text: 'Synthetic reports, signing, amendment and release to the patient portal.' },
    { stage: 'Follow-up', status: 'implemented', text: 'AfterSign: approved communications and tracked follow-up.' },
];
