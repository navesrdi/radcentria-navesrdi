// UI smoke check: renders pages per role in a real browser, reports console/page errors, saves screenshots.
// Usage: node scripts/ui-check.mjs [baseUrl] [outDir]   (uses the system Chrome/Edge via playwright-core)
import { chromium } from 'playwright-core';
import fs from 'node:fs';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = process.argv[3] ?? 'ui-check-output';
fs.mkdirSync(out, { recursive: true });

const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath, headless: true });
// Keep the floating judge guide minimized so it never covers the buttons under test.
const hideGuide = (ctx) => ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
const newContext = browser.newContext.bind(browser);
browser.newContext = async (opts) => {
    const c = await newContext(opts);
    await hideGuide(c);
    return c;
};
let failures = 0;

async function visit(page, path, name) {
    const errors = [];
    const onConsole = (m) => m.type() === 'error' && errors.push(m.text());
    const onError = (e) => errors.push(e.message);
    page.on('console', onConsole);
    page.on('pageerror', onError);
    const res = await page.goto(base + path, { waitUntil: 'networkidle' });
    await page.waitForTimeout(400);
    await page.screenshot({ path: `${out}/${name}.png`, fullPage: true });
    page.off('console', onConsole);
    page.off('pageerror', onError);
    const ok = res && res.status() < 400 && errors.length === 0;
    if (!ok) failures++;
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${name.padEnd(28)} ${res?.status()} ${errors.join(' | ').slice(0, 300)}`);
}

async function enterAs(context, roleText, institution) {
    const page = await context.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: institution });
    await Promise.all([
        page.waitForURL((u) => u.pathname !== '/', { timeout: 15000 }),
        card.locator('button', { hasText: roleText }).first().click(),
    ]);
    await page.waitForLoadState('networkidle');
    return page;
}

const desktop = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const landing = await desktop.newPage();
await visit(landing, '/', 'landing');

for (const [role, paths] of [
    ['Nurse', ['/worklist', '/passport/scan']],
    ['Technologist', ['/worklist', '/protocols']],
    ['Radiologist', ['/worklist', '/evidence', '/aftersign']],
    ['Admin', ['/admin']],
]) {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await enterAs(ctx, role, 'RadCentria Medical Center');
    for (const p of paths) await visit(page, p, `${role.toLowerCase()}-${p.replaceAll('/', '_')}`);
    if (role !== 'Admin') {
        await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
        const href = await page.locator('a', { hasText: 'Open' }).first().getAttribute('href', { timeout: 5000 }).catch(() => null);
        if (!href) { failures++; console.log(`FAIL  ${role}: no case link on worklist`); }
        if (href) await visit(page, new URL(href, base).pathname, `${role.toLowerCase()}-case`);
    }
    await ctx.close();
}

const mobile = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true });
const patient = await enterAs(mobile, 'Patient', 'RadCentria Medical Center');
await visit(patient, new URL(patient.url()).pathname, 'patient-mobile');

await browser.close();
console.log(failures ? `\n${failures} page(s) failed` : '\nAll pages rendered without errors');
process.exit(failures ? 1 : 0);
