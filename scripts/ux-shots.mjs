// UX overhaul screenshots, one per role screen, via the judge scenarios (landing → scenario → guide "Open as …").
// Usage: node scripts/ux-shots.mjs [base-url] [outDir] [only=patient,nurse,...]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = process.argv[3] ?? 'ui-check-output/ux';
const only = process.argv[4] ? process.argv[4].split(',') : null;
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath, headless: true });

async function start(page, example, scenario) {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    await page.locator('#judge-inst').selectOption({ label: example });
    await Promise.all([page.waitForURL((u) => u.pathname !== '/', { timeout: 30000 }), page.getByRole('button', { name: new RegExp(scenario) }).first().click()]);
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(800);
}
async function openAs(page, role) {
    const url = page.url();
    const btn = role
        ? page.locator('aside[aria-label="Guided demo"]').getByRole('button', { name: `Open as ${role}` })
        : page.locator('aside[aria-label="Guided demo"]').getByRole('button', { name: /^Open as/ });
    await Promise.all([page.waitForURL((u) => u.href !== url, { timeout: 30000 }), btn.first().click()]);
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(800);
}
async function enterRole(page, role) {
    // Switch to another member of the private sandbox team via the guide's "Open as" of any step for that role.
    await page.evaluate(() => localStorage.setItem('demo-guide-open', 'true'));
    await page.reload({ waitUntil: 'networkidle' });
    const steps = page.locator('aside[aria-label="Guided demo"]');
    await steps.waitFor();
    return openAs(page, role);
}

async function shared(page, hospital, role, caseId) {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: hospital });
    await Promise.all([page.waitForURL((u) => u.pathname !== '/'), card.locator('button', { hasText: role }).first().click()]);
    await page.waitForLoadState('networkidle');
    await page.goto(`${base}/cases/${caseId}`, { waitUntil: 'networkidle' });
    await page.waitForTimeout(600);
}
const shots = {
    tech: async (vp, tag) => {
        const ctx = await browser.newContext({ viewport: vp });
        const page = await ctx.newPage();
        await page.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
        await shared(page, 'Brazilian Medical Center', 'Technologist', 8);
        await page.screenshot({ path: `${out}/tech-${tag}.png` });
        await page.screenshot({ path: `${out}/tech-full-${tag}.png`, fullPage: true });
        await ctx.close();
    },
    rad: async (vp, tag) => {
        const ctx = await browser.newContext({ viewport: vp });
        const page = await ctx.newPage();
        await page.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
        await shared(page, 'Brazilian Medical Center', 'Radiologist', 8);
        await page.screenshot({ path: `${out}/rad-decision-${tag}.png` });
        await page.screenshot({ path: `${out}/rad-decision-full-${tag}.png`, fullPage: true });
        await ctx.close();
    },
    patient: async (vp, tag) => {
        const ctx = await browser.newContext({ viewport: vp });
        const page = await ctx.newPage();
        await page.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
        await start(page, 'Brazil-style example', 'Contrast safety');
        await page.screenshot({ path: `${out}/patient-home-${tag}.png` });
        await page.getByRole('button', { name: /Start pre-screening/ }).click();
        await page.waitForTimeout(500);
        await page.screenshot({ path: `${out}/patient-questionnaire-${tag}.png` });
        await ctx.close();
    },
    nurse: async (vp, tag) => {
        const ctx = await browser.newContext({ viewport: vp });
        const page = await ctx.newPage();
        await start(page, 'US-style example', 'Urgent handoff');
        await openAs(page, 'Nurse');
        await page.evaluate(() => localStorage.setItem('demo-guide-open', 'false'));
        await page.reload({ waitUntil: 'networkidle' });
        await page.screenshot({ path: `${out}/nurse-urgent-${tag}.png` });
        await page.screenshot({ path: `${out}/nurse-urgent-full-${tag}.png`, fullPage: true });
        await ctx.close();
    },
    worklist: async (vp, tag) => {
        const ctx = await browser.newContext({ viewport: vp });
        const page = await ctx.newPage();
        await start(page, 'Brazil-style example', 'Urgent handoff');
        await openAs(page, 'Nurse');
        await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
        await page.evaluate(() => localStorage.setItem('demo-guide-open', 'false'));
        await page.reload({ waitUntil: 'networkidle' });
        await page.screenshot({ path: `${out}/worklist-${tag}.png` });
        await ctx.close();
    },
    radiologist: async (vp, tag) => {
        const ctx = await browser.newContext({ viewport: vp });
        const page = await ctx.newPage();
        await page.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
        await start(page, 'US-style example', 'AfterSign');
        await page.screenshot({ path: `${out}/radiologist-aftersign-${tag}.png` });
        await page.screenshot({ path: `${out}/radiologist-aftersign-full-${tag}.png`, fullPage: true });
        await ctx.close();
    },
    admin: async (vp, tag) => {
        const ctx = await browser.newContext({ viewport: vp });
        const page = await ctx.newPage();
        await page.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
        await page.goto(base + '/', { waitUntil: 'networkidle' });
        await page.locator('div.rounded-lg.border', { hasText: 'US Medical Center' }).locator('button', { hasText: 'Admin' }).first().click();
        await page.waitForURL((u) => u.pathname !== '/');
        await page.waitForLoadState('networkidle');
        await page.screenshot({ path: `${out}/admin-${tag}.png` });
        await ctx.close();
    },
};

for (const [name, fn] of Object.entries(shots)) {
    if (only && !only.includes(name)) continue;
    for (const [vp, tag] of [
        [{ width: 1440, height: 900 }, '1440'],
        [{ width: 390, height: 844 }, '390'],
    ]) {
        try {
            await fn(vp, tag);
            console.log(`shot ${name} ${tag}`);
        } catch (e) {
            console.log(`FAIL ${name} ${tag}: ${e.message.split('\n')[0]}`);
        }
    }
}
await browser.close();
