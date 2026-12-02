// MRI Safety scenario in a real browser (Sprint 5), against an ISOLATED server with offline AI:
// nurse opens the seeded MRI example → Navigator → records an implant with documentation → refers to the MR safety
// team; radiologist verifies it. Screenshots in ui-check-output/mri/. Also checks pt-BR and es-419 renders.
// Usage: node scripts/mri-check.mjs [base-url]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = 'ui-check-output/mri';
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath, headless: true });
const ctx = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
const fail = (m) => {
    throw new Error(m);
};

async function enterShared(hospital, role) {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: hospital });
    await Promise.all([page.waitForURL((u) => u.pathname !== '/'), card.locator('button', { hasText: role }).first().click()]);
    await page.waitForLoadState('networkidle');
}

try {
    await enterShared('RadCentria Medical Center', 'Nurse');
    await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
    await Promise.all([page.waitForURL(/\/cases\/\d+$/), page.getByRole('link', { name: /Jordan Implant|Rafael Implante/ }).first().click()]);
    const caseUrl = page.url();
    await page.getByRole('link', { name: 'Open the MRI Safety Navigator' }).click();
    await page.waitForURL(/mri-safety/);
    await page.waitForLoadState('networkidle');
    if (!(await page.getByText('mri.implant_not_recorded').count())) fail('Pending implant item not shown');
    await page.screenshot({ path: `${out}/01-navigator-pending.png`, fullPage: true });

    // Nurse records the implant (synthetic device) with documentation.
    await page.getByRole('button', { name: 'Record an implant or device' }).click();
    await page.getByLabel('Category').selectOption('neurostimulator');
    await page.getByLabel('Manufacturer').fill('Synthetic Neuro Inc.');
    await page.getByLabel('Exact model').fill('SN-200 (synthetic)');
    await page.getByLabel('Match to documentation').selectOption('exact');
    await page.getByLabel('MR status recorded from the documentation').selectOption('MR_CONDITIONAL');
    await page.getByLabel('Labeled conditions (as written in the documentation)').fill('As transcribed from the synthetic labeling.');
    await page.getByLabel('Local scanner checked against the conditions').fill('1.5 T (synthetic)');
    await page.getByRole('button', { name: 'Add documentation' }).click();
    await page.getByLabel('Title').fill('Synthetic labeling document');
    await Promise.all([page.waitForResponse((r) => r.url().includes('/mri-safety/implants') && r.request().method() === 'POST'), page.getByRole('button', { name: 'Save record' }).click()]);
    await page.getByText('Not verified').first().waitFor({ timeout: 15000 }).catch(() => fail('New record should be "Not verified"'));
    await page.screenshot({ path: `${out}/02-navigator-recorded.png`, fullPage: true });

    // Referral to the MR safety team (the case must be at nursing review first).
    const refer = page.getByLabel('What the MR safety team should review (required)');
    if (await refer.count()) {
        await refer.fill('Please verify the stimulator labeling (synthetic).');
        await Promise.all([page.waitForResponse((r) => r.url().includes('refer_mr_safety')), page.getByRole('button', { name: 'Refer to the MR safety team' }).last().click()]);
        await page.waitForLoadState('networkidle');
    }
    console.log('• nurse recorded the implant' + ((await refer.count()) ? '' : ' (referral available after nursing review)'));

    // Radiologist verifies it.
    await enterShared('RadCentria Medical Center', 'Radiologist');
    await page.goto(caseUrl.replace(/\/cases\/(\d+)$/, '/cases/$1/mri-safety'), { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: 'Verify as MR safety reviewer' }).click();
    await page.getByLabel('Verification note (what you checked; recorded with your name)').fill('Checked the synthetic labeling against the local scanner.');
    await page.getByLabel(/I checked each labeled condition/).check();
    await Promise.all([page.waitForResponse((r) => r.url().includes('/verify')), page.getByRole('button', { name: 'Record verification' }).click()]);
    await page.getByText(/Verified by/).first().waitFor({ timeout: 15000 }).catch(() => fail('Verification not shown'));
    await page.waitForLoadState('networkidle');
    if (!(await page.getByText('mri.conditional_review').count())) fail('Conditional review item should remain (decision still required)');
    await page.screenshot({ path: `${out}/03-navigator-verified.png`, fullPage: true });
    console.log('• radiologist verified; an explicit decision is still required (never auto-cleared)');

    for (const [code, label] of [['pt-BR', 'Português'], ['es-419', 'Español']]) {
        await ctx.addCookies([{ name: 'rc_locale', value: code, url: base }]);
        await page.reload({ waitUntil: 'networkidle' });
        await page.screenshot({ path: `${out}/04-navigator-${code}.png`, fullPage: true });
        console.log(`• rendered in ${label}`);
    }
    await ctx.addCookies([{ name: 'rc_locale', value: 'en', url: base }]);
    if (errors.length) fail('Page errors: ' + errors.join(' | '));
    console.log('MRI check: PASS');
} catch (e) {
    await page.screenshot({ path: `${out}/failure.png`, fullPage: true }).catch(() => {});
    console.error('MRI check: FAIL —', e.message);
    process.exitCode = 1;
} finally {
    await browser.close();
}
