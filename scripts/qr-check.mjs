// Imaging Passport end to end (R07, real browser, ISOLATED server): QR emitted → decoded from the rendered image
// (ZXing) → parsed by the scanner's own parser → nurse confirmation page → POST → single authorized consumption;
// a second redemption is refused. Usage: node --experimental-strip-types scripts/qr-check.mjs [base-url]
import fs from 'node:fs';
import { chromium } from 'playwright-core';
import { tokenFromScan } from '../resources/js/lib/passport-token.ts';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const exe = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath: exe, headless: true });
let failed = 0;
const check = (ok, msg) => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}`);
    if (!ok) failed++;
};
const origin = new URL(base).origin;
// Parser unit checks (same code the scanner runs).
check(tokenFromScan(`${origin}/p#t=${'a'.repeat(43)}`, origin) === 'a'.repeat(43), 'parser: fragment format accepted');
check(tokenFromScan(`${origin}/p/${'b'.repeat(43)}`, origin) === 'b'.repeat(43), 'parser: legacy path format accepted');
check(tokenFromScan(`https://evil.example/p#t=${'a'.repeat(43)}`, origin) === null, 'parser: other origin rejected');
check(tokenFromScan(`${origin}/p#t=short`, origin) === null && tokenFromScan(`${origin}/x#t=${'a'.repeat(43)}`, origin) === null, 'parser: malformed token or path rejected');

const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
const page = await ctx.newPage();
await page.goto(base + '/', { waitUntil: 'networkidle' });
await Promise.all([page.waitForURL(/\/my\/cases\/\d+/), page.locator('div.rounded-lg.border', { hasText: 'RadCentria Medical Center' }).getByRole('button', { name: /Start a fresh sandbox case/ }).click()]);
const caseId = page.url().match(/cases\/(\d+)/)[1];
await page.reload({ waitUntil: 'networkidle' }); // data-page reflects the first load only
// Answer and submit through the real endpoints of this patient session.
const submitted = await page.evaluate(async (id) => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')).split('=')[1]);
    const headers = { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' };
    const page = JSON.parse(document.getElementById('app').dataset.page);
    const keys = page.props.questions.filter((q) => q.type === 'tri').map((q) => q.key);
    let version = page.props.case.version;
    await fetch(`/my/cases/${id}/intake`, { method: 'POST', headers, body: JSON.stringify({ version, items: keys.map((k) => ({ key: k, value: 'no' })) }) });
    version += 1;
    const r = await fetch(`/cases/${id}/actions/submit_intake`, { method: 'POST', headers, body: JSON.stringify({ version }) });
    return r.status;
}, caseId);
await page.reload({ waitUntil: 'networkidle' });
const svg = page.locator('svg').filter({ has: page.locator('rect, path') }).first();
check((await page.getByText(/Imaging Passport|Passaporte/).count()) > 0, `patient sees the Imaging Passport after submitting (HTTP ${submitted})`);

await page.addScriptTag({ path: 'node_modules/@zxing/library/umd/index.min.js' });
const decoded = await page.evaluate(async () => {
    const svg = document.querySelector('div[role="img"].bg-white svg');
    const xml = new XMLSerializer().serializeToString(svg);
    const img = new Image();
    img.src = 'data:image/svg+xml;base64,' + btoa(unescape(encodeURIComponent(xml)));
    await img.decode();
    const ZX = window.ZXing;
    const hints = new Map([[ZX.DecodeHintType.TRY_HARDER, true]]);
    for (const size of [240, 320, 400, 480, 560]) {
        const pad = 32;
        const c = document.createElement('canvas');
        c.width = c.height = size + pad * 2;
        const g = c.getContext('2d');
        g.imageSmoothingEnabled = false;
        g.fillStyle = '#fff';
        g.fillRect(0, 0, c.width, c.height);
        g.drawImage(img, pad, pad, size, size);
        try {
            const bmp = new ZX.BinaryBitmap(new ZX.HybridBinarizer(new ZX.HTMLCanvasElementLuminanceSource(c)));
            return new ZX.QRCodeReader().decode(bmp, hints).getText();
        } catch {
            // try the next scale
        }
    }
    throw new Error('QR not decodable at any scale');
});
const token = tokenFromScan(decoded, origin);
check(!!token && decoded.includes('/p#t='), `QR decodes to a fragment link and the scanner parser extracts the token (${decoded.replace(/t=.*/, 't=…')})`);
void svg;

// Nurse of the same sandbox redeems it once.
await page.goto(base + '/', { waitUntil: 'networkidle' });
await Promise.all([page.waitForURL((u) => u.pathname !== '/'), page.locator('#sandbox-team button', { hasText: 'Nurse' }).first().click()]);
const posts = [];
page.on('request', (r) => {
    if (r.method() === 'POST' && r.url().includes('/passport/redeem')) posts.push(r.postDataJSON?.() ?? r.postData());
});
const resp = await page.goto(decoded, { waitUntil: 'networkidle' });
check((await page.getByRole('button', { name: /Open passport/ }).isEnabled()) && !page.url().includes('#t='), `nurse confirmation page reads the fragment and drops it from the address bar (HTTP ${resp.status()})`);
await Promise.all([page.waitForURL(new RegExp(`/cases/${caseId}$`)), page.getByRole('button', { name: /Open passport/ }).click()]);
check(posts.length === 1, 'exactly one authenticated POST redeems the passport');
await page.goto(decoded, { waitUntil: 'networkidle' });
const second = await Promise.all([page.waitForURL(/passport\/scan/, { timeout: 10000 }), page.getByRole('button', { name: /Open passport/ }).click()]).then(() => true, () => false);
await page.waitForLoadState('networkidle');
const alertText = (await page.locator('[role=alert]').allInnerTexts()).join(' ');
check(second && alertText.length > 0 && !page.url().includes(`/cases/${caseId}`), `a second redemption of the same QR is refused (${page.url().replace(base, '')}: ${alertText.slice(0, 80)})`);
await browser.close();
console.log(failed ? `\n${failed} check(s) failed` : '\nImaging Passport QR: all checks passed');
process.exit(failed ? 1 : 0);
