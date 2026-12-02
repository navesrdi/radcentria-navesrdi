// Marie's protocol recommendation (real browser, ISOLATED server): the card renders on the radiologist workspace for
// the shared demo cases, shows a recommended protocol or a labeled "none", "Use this protocol" fills only the protocol
// field (no decision preselected), and no 4xx/5xx response is seen. Usage: node scripts/protorec-check.mjs [base] [outDir]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = process.argv[3] ?? 'docs/screenshots/protocol-recommendation';
fs.mkdirSync(out, { recursive: true });
const exe = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath: exe, headless: true });
let failed = 0;
const check = (ok, msg) => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}`);
    if (!ok) failed++;
};

for (const [hospital, role] of [['RadCentria Medical Center', 'Radiologist'], ['RadCentria Medical Center', 'Technologist']]) {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
    const page = await ctx.newPage();
    const bad = [];
    page.on('response', (r) => r.status() >= 400 && bad.push(`${r.status()} ${new URL(r.url()).pathname}`));
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: hospital });
    await Promise.all([page.waitForURL((u) => u.pathname !== '/'), card.locator('button', { hasText: role }).first().click()]);
    await page.waitForLoadState('networkidle');
    await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
    const ids = [...new Set((await page.locator('a[href*="/cases/"]').evaluateAll((as) => as.map((a) => a.getAttribute('href')))).map((h) => h.match(/cases\/(\d+)/)?.[1]).filter(Boolean))].slice(0, 4);
    let shown = 0;
    for (const id of ids) {
        await page.goto(`${base}/cases/${id}`, { waitUntil: 'networkidle' });
        const rec = page.locator('section[aria-labelledby="protorec-h"]');
        if (!(await rec.count())) continue;
        shown++;
        await rec.locator('text=/Recommended protocol|No protocol recommended|unavailable/').first().waitFor({ timeout: 10000 });
        const text = (await rec.innerText()).replace(/\s+/g, ' ');
        check(/Rule-based suggestion|Suggested by Marie/.test(text) || /unavailable/.test(text), `${role} case ${id}: origin labeled — ${text.slice(0, 140)}`);
        await rec.scrollIntoViewIfNeeded();
        await page.screenshot({ path: `${out}/${role.toLowerCase()}-case-${id}.png` });
        const use = rec.getByRole('button', { name: 'Use this protocol in my decision' });
        if (await use.count()) {
            await use.click();
            await page.waitForTimeout(500);
            const decisionChecked = await page.locator('[role=radio][aria-checked=true]').count();
            check(decisionChecked === 0, `${role} case ${id}: no decision preselected after "Use this protocol"`);
            const sel = page.locator('#act-select_protocol');
            if (await sel.count()) check((await sel.inputValue()) !== '', `${role} case ${id}: protocol field filled`);
        }
    }
    check(role === 'Technologist' || shown > 0, `${role}: recommendation card shown on ${shown}/${ids.length} cases`);
    check(bad.length === 0, `${role}: no 4xx/5xx (${bad.join(', ')})`);
    await ctx.close();
}
await browser.close();
console.log(failed ? `FAILED ${failed}` : 'ALL PASS');
process.exit(failed ? 1 : 0);
