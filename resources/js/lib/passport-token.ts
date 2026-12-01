/**
 * Extract the opaque passport token from a scanned QR (R07). Accepts only THIS site's passport links, in both
 * formats: the current one with the token in the URL fragment (`/p#t=…`, never sent to servers or logs) and the
 * older path form (`/p/{token}`). Anything else (another origin, another path, a malformed token) is rejected.
 */
const TOKEN = /^[A-Za-z0-9_-]{20,100}$/;

export function tokenFromScan(text: string, origin: string): string | null {
    let url: URL;
    try {
        url = new URL(text.trim(), origin);
    } catch {
        return null;
    }
    if (url.origin !== origin) return null;
    if (url.pathname === '/p') {
        const t = new URLSearchParams(url.hash.replace(/^#/, '')).get('t');
        return t && TOKEN.test(t) ? t : null;
    }
    const m = url.pathname.match(/^\/p\/([A-Za-z0-9_-]{20,100})$/);
    return m ? m[1] : null;
}
