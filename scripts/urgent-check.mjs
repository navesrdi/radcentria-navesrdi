// Urgent handoff journey in a real browser, both presets, against an ISOLATED server with offline AI:
// patient uses "Need help now?" → "I feel unwell right now" → sends an urgent alert → submits → nurse (guide, one device) imports the passport → acknowledges the
// alert → documents the in-person assessment → (optionally) asks for physician review → resolves → the routine path
// resumes only with the remaining clinical checks intact. Screenshots in ui-check-output/urgent/.
// Usage: node scripts/urgent-check.mjs [base-url] [sp|us|both]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const which = process.argv[3] ?? 'both';
const presets = { sp: 'Brazilian Medical Center', us: 'US Medical Center' };
const outRoot = 'ui-check-output/urgent';
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(
    (p) => fs.existsSync(p),
);
const browser = await chromium.launch({ executablePath, headless: true });
let failed = 0;

for (const key of which === 'both' ? ['sp', 'us'] : [which]) {
    const out = `${outRoot}/${key}`;
    fs.mkdirSync(out, { recursive: true });
    const ctx = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
    await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    let n = 0;
    const shot = (name) => page.screenshot({ path: `${out}/${String(++n).padStart(2, '0')}-${name}.png`, fullPage: true });
    // Track XHR/fetch in flight: networkidle ignores requests made after the page load (Inertia visits).
    let inflight = 0;
    const isApi = (r) => ['xhr', 'fetch', 'document'].includes(r.resourceType());
    page.on('request', (r) => isApi(r) && inflight++);
    page.on('requestfinished', (r) => isApi(r) && inflight--);
    page.on('requestfailed', (r) => isApi(r) && inflight--);
    const settle = async () => {
        await page.waitForTimeout(300);
        let quiet = 0;
        for (let i = 0; i < 200 && quiet < 3; i++) {
            quiet = inflight <= 0 ? quiet + 1 : 0;
            await page.waitForTimeout(100);
        }
        await page.waitForTimeout(150);
    };
    const post = async (locator, urlPart) => {
        await locator.first().waitFor({ state: 'visible' });
        await Promise.all([
            page.waitForResponse((r) => r.request().method() !== 'GET' && r.url().includes(urlPart), { timeout: 30000 }),
            locator.first().click(),
        ]);
        await settle();
    };
    const fail = (m) => {
        throw new Error(m);
    };
    try {
        console.log(`\n### ${presets[key]}`);
        await page.goto(base + '/', { waitUntil: 'networkidle' });
        const card = page.locator('div.rounded-lg.border', { hasText: presets[key] });
        await Promise.all([page.waitForURL(/\/my\/cases\/\d+/), card.getByRole('button', { name: /Start a fresh sandbox case/ }).click()]);
        await settle();
        const caseId = page.url().match(/cases\/(\d+)/)[1];

        // Patient reports current symptoms before finishing the questionnaire.
        // "Need help now?" → "I feel unwell right now" → explicit confirmation (no accidental alert).
        await page.getByRole('button', { name: 'Need help now?' }).first().click();
        await page.getByRole('button', { name: /I feel unwell right now/ }).click();
        await post(page.getByRole('button', { name: 'Send an urgent alert to my care team' }), '/urgent');
        await page
            .getByText(/Urgent alert sent|urgent alert was sent/)
            .first()
            .waitFor();
        await page.keyboard.press('Escape');
        await page.getByRole('dialog').waitFor({ state: 'detached' });
        console.log('• patient sent an urgent alert from "Need help now?" (two explicit steps)');

        const answers = {
            prior_contrast_reaction: 'No',
            kidney_disease: 'No',
            dialysis: 'No',
            diabetes: 'No',
            metformin: 'No',
            hypertension_treated: 'No',
            pregnancy: 'No',
        };
        {
            const start = page.getByRole('button', { name: /Start pre-screening|Continue pre-screening/ });
            await start.first().click();
            await page.locator('#q-step-h').waitFor();
        }
        for (let s = 0; s < 12; s++) {
            if (await page.getByRole('heading', { name: 'Review your answers' }).count()) break;
            for (const [k, v] of Object.entries(answers)) {
                const group = page.locator(`#q-${k} [role="radiogroup"]`);
                if (!(await group.count())) continue;
                const radio = group.getByRole('radio', { name: v, exact: true });
                if ((await radio.getAttribute('aria-checked')) === 'true') continue;
                await post(radio, '/intake');
            }
            await page.waitForTimeout(300);
            const review = page.getByRole('button', { name: 'Review answers' });
            await ((await review.count()) ? review : page.getByRole('button', { name: 'Next', exact: true })).click();
        }
        await post(page.getByRole('button', { name: 'Submit pre-screening' }), '/');
        console.log('• pre-screening submitted');

        // Nurse via the judge guide (one device).
        await page.getByRole('button', { name: /Judge guide/ }).click();
        // The compact guide shows the alert first; the full list has the nurse's passport step.
        if (await page.getByRole('button', { name: 'All steps' }).count()) await page.getByRole('button', { name: 'All steps' }).click();
        await Promise.all([
            page.waitForURL(/\/passport\/scan/),
            page
                .getByRole('button', { name: /Open as Nurse/ })
                .last()
                .click(),
        ]);
        await page.getByRole('button', { name: /Minimize guide/ }).click();
        await Promise.all([
            page.waitForURL(new RegExp(`/cases/${caseId}$`)),
            page.getByRole('button', { name: "Import patient's Imaging Passport" }).click(),
        ]);
        await settle();
        await shot('nurse-urgent-panel');
        const panel = page.locator('#urgent-panel');
        if (!(await panel.count())) fail('Urgent assessment panel not shown to the nurse');
        console.log('• nurse sees the urgent assessment panel');

        // 1. Acknowledge (not a resolution).
        await post(panel.getByRole('button', { name: 'Acknowledge alert' }), '/urgent');
        if (!(await panel.getByText('Acknowledged').count())) fail('Alert should show "Acknowledged"');
        // 2. Document the in-person assessment.
        await panel.getByLabel('In-person assessment').fill('Seen at the desk: mild nausea only, breathing normal, vitals stable (simulated).');
        await panel.getByLabel('Action taken').fill('Observed for 15 minutes; no further symptoms (simulated).');
        await post(panel.getByRole('button', { name: 'Save assessment' }), '/urgent');
        // 3. Ask for physician review (optional path) — still not resolved.
        await panel.getByLabel('Question for the radiologist').fill('Please confirm the exam can proceed after this episode (simulated).');
        await post(panel.getByRole('button', { name: 'Request physician review' }), '/urgent');
        if (!(await panel.getByText('Referred for physician review').count())) fail('Alert should show the referral');
        await shot('nurse-after-referral');
        // Routine progression still blocked.
        const complete = page.getByRole('button', { name: /Complete nursing validation/ });
        if ((await complete.count()) && (await complete.isEnabled())) fail('Routine progression must stay blocked before resolution');
        // 4. Resolve with justification. Standing-protocol example: nursing may resolve. Physician-first example: the
        //    institution requires a physician, so the nurse sees why and the radiologist resolves.
        const enter = async (role) => {
            await page.goto(base + '/', { waitUntil: 'networkidle' });
            await Promise.all([
                page.waitForURL((u) => u.pathname !== '/'),
                page.locator('#sandbox-team').locator('button', { hasText: role }).first().click(),
            ]);
            await settle();
            if (!page.url().endsWith(`/cases/${caseId}`)) await page.goto(`${base}/cases/${caseId}`, { waitUntil: 'networkidle' });
        };
        if (key === 'us') {
            if (!(await panel.getByText(/a physician resolves urgent alerts/).count())) fail('Nurse should see the physician-resolution policy');
            await enter('Radiologist');
        }
        const rpanel = page.locator('#urgent-panel');
        await rpanel.getByLabel('Resolution and justification').fill('Assessment documented; symptoms resolved (simulated).');
        await post(rpanel.getByRole('button', { name: 'Resolve alert' }), '/actions/resolve_urgent_alert');
        if (await page.locator('#urgent-panel [data-status="OPEN"]').count()) fail('Alert still open after resolution');
        await shot('resolved');
        console.log(`• acknowledged → assessed → referred → resolved by ${key === 'us' ? 'the radiologist (policy)' : 'the nurse'} (history kept)`);
        if (key === 'us') await enter('Nurse');

        // Remaining checks are untouched: the nurse still validates the patient answers.
        let guard = 0;
        while ((await page.getByRole('button', { name: 'Confirm', exact: true }).count()) && guard++ < 15) {
            await post(page.getByRole('button', { name: 'Confirm', exact: true }), '/facts');
        }
        await page.getByRole('button', { name: 'Add Serum creatinine' }).click();
        await page.locator('#v-serum_creatinine').fill('0.9');
        await page.locator('#d-serum_creatinine').fill(new Date(Date.now() - 2 * 86400000).toISOString().slice(0, 10));
        await post(page.getByRole('button', { name: 'Save with provenance' }), '/facts');
        await post(page.getByRole('button', { name: /Complete nursing validation/ }), '/action');
        const header = await page.locator('header:has(h1)').first().innerText();
        if (/Nursing review/i.test(header)) fail('Nursing review did not complete after resolution: ' + header.slice(0, 160));
        await shot('nurse-routed-onward');
        console.log('• routine path resumed: ' + header.split('\n').slice(0, 2).join(' · '));
        if (errors.length) fail('Page errors: ' + errors.join(' | '));
        console.log(`PASS ${presets[key]}`);
    } catch (e) {
        failed++;
        console.error(`FAIL ${presets[key]}: ${e.message}`);
        await shot('failure').catch(() => {});
    } finally {
        await ctx.close();
    }
}
await browser.close();
if (failed) process.exit(1);
console.log('\nUrgent handoff: all checks passed');
