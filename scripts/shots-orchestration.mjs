// Screenshots for the orchestration round (docs/screenshots/orch-*.png), against an ISOLATED server with offline AI:
// landing judge entry + 7 stages, the radiologist's Imaging orders scenario A (Protocol Proposal Card) and scenario F.
// Usage: node scripts/shots-orchestration.mjs [base-url]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = 'docs/screenshots';
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(
    (p) => fs.existsSync(p),
);
const browser = await chromium.launch({ executablePath, headless: true });
const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));

try {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    await page.locator('#judge-heading').scrollIntoViewIfNeeded();
    await page.locator('section[aria-labelledby="judge-heading"]').screenshot({ path: `${out}/orch-landing-judge.png` });
    await page.locator('#journey').screenshot({ path: `${out}/orch-landing-7-stages.png` });

    const card = page.locator('div.rounded-lg.border', { hasText: 'Brazilian Medical Center' });
    await Promise.all([page.waitForURL((u) => u.pathname !== '/'), card.locator('button', { hasText: 'Radiologist' }).first().click()]);
    await page.waitForLoadState('networkidle');
    await page.goto(base + '/orders', { waitUntil: 'networkidle' });
    for (const key of ['A', 'F']) {
        if (key !== 'A') await page.goto(base + '/orders', { waitUntil: 'networkidle' });
        await Promise.all([page.waitForURL(/\/orders\/\d+$/), page.getByRole('button', { name: new RegExp(`^${key}\\.`) }).click()]);
        await page.waitForLoadState('networkidle');
        await page.screenshot({ path: `${out}/orch-order-scenario-${key}.png`, fullPage: true });
    }
    if (errors.length) throw new Error('Page errors: ' + errors.join(' | '));
    console.log('Screenshots saved in ' + out);
} catch (e) {
    console.error('FAIL ' + e.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
