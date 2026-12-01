import { type AgentRunState } from '@/types/case';

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

async function postJson<T>(url: string, body: Record<string, unknown>): Promise<T> {
    const res = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        throw new Error((data as { message?: string }).message || `Request failed (${res.status})`);
    }
    return data as T;
}

/**
 * Step runner client: one model call per request, so no request approaches the host's PHP time limit.
 * Calls onUpdate after every step so the UI can render the trace live.
 */
export async function runAgent(
    caseId: number,
    body: { channel: string; message?: string; mode?: string },
    onUpdate: (r: AgentRunState) => void,
): Promise<AgentRunState> {
    let run = await postJson<AgentRunState>(route('agent.start', caseId), body);
    onUpdate(run);
    let guard = 0;
    while (run.status === 'running' && guard++ < 8) {
        run = await postJson<AgentRunState>(route('agent.step', run.id), {});
        onUpdate(run);
    }
    return run;
}
