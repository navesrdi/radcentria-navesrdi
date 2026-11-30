export type Tone = 'info' | 'pending' | 'review' | 'done' | 'neutral';

export interface CaseHeader {
    id: number;
    reference: string;
    examName: string;
    examCode: string;
    modality: string;
    contrast: string;
    indication: string | null;
    scheduledAt: string | null;
    state: string;
    stateLabel: string;
    stateTone: Tone;
    version: number;
    preset: string;
    presetLabel: string;
    institution: string;
    isSandbox: boolean;
    scenario: string | null;
    patient: { name: string; age: number; sex: string; mrn: string; synthetic: boolean; external: string | null };
    protocol: Protocol | null;
    updatedAt: string | null;
}

export interface Protocol {
    id: number;
    code: string;
    name: string;
    modality: string;
    bodyRegion: string;
    contrast: string;
    indications: string;
    notes: string | null;
    status: string;
    standingEligible: boolean;
    synthetic: boolean;
}

export interface Fact {
    id: number;
    key: string;
    label: string;
    value: string | null;
    unit: string | null;
    observedOn: string | null;
    source: 'patient_reported' | 'staff_confirmed' | 'imported' | 'calculated';
    sourceLabel: string;
    sourceDetail: string | null;
    author: { name: string; role: string } | null;
    note: string | null;
    supersedesId: number | null;
    status: string;
    caseVersion: number;
    createdAt: string | null;
    previousValue?: string | null;
    previousSource?: string | null;
    changed?: boolean;
}

export interface FactItem {
    key: string;
    label: string;
    group: string;
    type: 'tri' | 'text' | 'choice' | 'lab';
    options: string[] | null;
    unit: string | null;
    safety: boolean;
    required: boolean;
    current: Fact | null;
    history: Fact[];
}

export interface EvidenceRef {
    sourceId: string;
    section: string;
}

export interface Finding {
    ruleId: string;
    ruleVersion: string;
    ruleStatus: string;
    outcome: string;
    message: string;
    sources: EvidenceRef[];
}

export interface Egfr {
    status: 'ok' | 'missing' | 'stale' | 'unreliable' | 'not_applicable';
    value: number | null;
    creatinine: number | null;
    observedOn: string | null;
    reason: string | null;
    equation: string;
    maxAgeDays: number;
}

export interface Screening {
    status: string;
    statusLabel: string;
    findings: Finding[];
    egfr: Egfr;
    ruleset: { id: string; version: string; status: string; title: string };
}

export interface EvidenceCard {
    id: string;
    title: string;
    organization: string;
    versionLabel: string;
    url: string;
    section: string;
    scope: string;
    audience: string;
    accessedOn: string | null;
    status: string;
    reviewer: string | null;
    summary: string;
    limitations: string;
    urlStatus: string;
    relevant?: boolean;
}

export interface WorkflowAction {
    name: string;
    label: string;
    reasonRequired: boolean;
    blockedReason: string | null;
}

export interface TimelineEvent {
    id: number;
    type: string;
    label: string;
    actor: string;
    role: string | null;
    fields: string[];
    from: string | null;
    to: string | null;
    version: number | null;
    at: string | null;
}

export interface Decision {
    id: number;
    decision: string;
    decisionLabel: string;
    rationale: string;
    protocol: { code: string; name: string } | null;
    evidenceIds: string[];
    reviewer: string;
    caseVersion: number;
    isStale: boolean;
    staleReason: string | null;
    createdAt: string | null;
}

export interface EscalationItem {
    id: number;
    reason: string;
    question: string;
    status: string;
    createdBy: string;
    caseVersion: number;
    snapshot: { screening?: { status: string; findings: Finding[] }; facts?: { key: string; label: string; value: string; unit: string | null; source: string }[] };
    agentRunId: number | null;
    createdAt: string | null;
}

export interface TraceStep {
    seq: number;
    type: 'model' | 'tool' | 'guard' | 'final' | 'error';
    label: string;
    detail?: string | null;
    tool?: string | null;
}

export interface AgentFinal {
    answer: string;
    relevantCaseFacts?: string[];
    unknowns?: string[];
    screeningStatus?: string;
    proposedNextStep?: string;
    requiresClinicianReview?: boolean;
    evidenceReferences?: EvidenceRef[];
    limitations?: string[];
    nextSteps?: string[];
    needsStaffAttention?: boolean;
    urgent?: boolean;
    removedReferences?: number;
    draft?: { reason: string; question: string } | null;
}

export interface AgentRunState {
    id: number;
    status: 'running' | 'completed' | 'failed';
    mode: 'live' | 'offline';
    steps: number;
    trace: TraceStep[];
    final: AgentFinal | null;
    error: string | null;
}

export interface ChatMessage {
    id: number;
    author: 'user' | 'agent';
    body: string;
    payload: (AgentFinal & { trace?: TraceStep[]; mode?: string }) | null;
    agentRunId: number | null;
    createdAt: string | null;
}

export interface WorklistRow {
    id: number;
    reference: string;
    patient: string;
    age: number;
    sex: string;
    exam: string;
    state: string;
    stateLabel: string;
    stateTone: Tone;
    screening: string | null;
    protocol: string | null;
    version: number;
    isSandbox: boolean;
    scenario: string | null;
    scheduledAt: string | null;
    updatedAt: string | null;
    nextAction?: string | null;
}
