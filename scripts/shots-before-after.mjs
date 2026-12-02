// Before/after screenshots of the main judge-facing screens (release candidate UX block).
// Usage: node scripts/shots-before-after.mjs <before-url> <after-url> [outDir]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const [before, after] = [process.argv[2] ?? 'http://127.0.0.1:8766', process.argv[3] ?? 'http://127.0.0.1:8765'];
const out = process.argv[4] ?? 'docs/screenshots/release-candidate';
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath, headless: true });

async function scenario(base, label, example, scenarioName, viewport, after) {
    const ctx = await browser.newContext({ viewport });
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    await page.locator('#judge-inst').selectOption({ label: example });
    await Promise.all([
        page.waitForURL((u) => u.pathname !== '/', { timeout: 30000 }),
        page.getByRole('button', { name: new RegExp(scenarioName) }).first().click(),
    ]);
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(1200);
    await after(page);
    await page.waitForTimeout(800);
    await page.screenshot({ path: `${out}/${label}.png` });
    await ctx.close();
}

for (const [tag, base] of [['before', before], ['after', after]]) {
    const openAs = async (page) => {
        const url = page.url();
        await Promise.all([page.waitForURL((u) => u.href !== url, { timeout: 30000 }), page.locator('aside[aria-label="Guided demo"]').getByRole('button', { name: /^Open as/ }).first().click()]);
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(1200);
    };
    await scenario(base, `${tag}-patient-home-390`, 'Brazil-style example', 'Contrast safety', { width: 390, height: 844 }, async (p) => {
        await p.evaluate(() => localStorage.setItem('demo-guide-open', 'false'));
        await p.reload({ waitUntil: 'networkidle' });
    });
    await scenario(base, `${tag}-patient-home-1280`, 'Brazil-style example', 'Routine imaging journey', { width: 1280, height: 900 }, async () => {});
    await scenario(base, `${tag}-nurse-urgent-1280`, 'US-style example', 'Urgent handoff', { width: 1280, height: 900 }, openAs);
    await scenario(base, `${tag}-aftersign-guide-390`, 'US-style example', 'AfterSign', { width: 390, height: 844 }, async (p) => {
        const b = p.getByRole('button', { name: 'Review & approve' }).first();
        await b.scrollIntoViewIfNeeded();
    });
    console.log(`${tag}: done`);
}
await browser.close();
