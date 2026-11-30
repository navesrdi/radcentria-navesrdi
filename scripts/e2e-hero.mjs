// End-to-end hero journey in a real browser (system Chrome via playwright-core):
// sandbox patient -> pre-screening -> passport -> nurse redeems + validates -> technologist escalates
// (assistant-drafted) -> radiologist decides -> technologist acknowledges, acquires, closes.
// Usage: node scripts/e2e-hero.mjs [baseUrl] [outDir] [hospital]
import { chromium } from 'playwright-core';
import fs from 'node:fs';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = process.argv[3] ?? 'ui-check-output/e2e';
const hospital = process.argv[4] ?? 'Demo Hospital São Paulo';
fs.mkdirSync(out, { recursive: true });

const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath, headless: true });
const ctx = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
let n = 0;
const shot = async (name) => page.screenshot({ path: `${out}/${String(++n).padStart(2, '0')}-${name}.png` });
// Give the click's request time to start, then wait until the network is quiet.
const settle = async () => {
    await page.waitForTimeout(400);
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(250);
};
const step = (msg) => console.log(`• ${msg}`);
const flashError = async () => {
    const a = page.locator('[role="alert"]');
    return (await a.count()) ? (await a.first().innerText()).trim() : null;
};

async function enter(role) {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: hospital });
    await Promise.all([page.waitForURL((u) => u.pathname !== '/'), card.locator('button', { hasText: role }).first().click()]);
    await settle();
}

// Click and wait for the resulting POST and the page reload that follows it.
async function clickAndWait(locator, urlPart) {
    const btn = locator.first();
    await btn.waitFor({ state: 'visible' });
    await page.waitForFunction((el) => !el.disabled, await btn.elementHandle(), { timeout: 15000 });
    await Promise.all([page.waitForResponse((r) => r.request().method() !== 'GET' && r.url().includes(urlPart), { timeout: 30000 }), btn.click()]);
    await settle();
}

async function clickAction(label) {
    await clickAndWait(page.getByRole('button', { name: label, exact: false }), '/');
    const err = await flashError();
    if (err && !/Done:|Saved|redeemed|Passport/i.test(err)) throw new Error(`After "${label}": ${err}`);
}

try {
    // 1. Patient (mobile-sized) creates a sandbox case.
    await page.setViewportSize({ width: 420, height: 900 });
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: hospital });
    await Promise.all([page.waitForURL(/\/my\/cases\/\d+/), card.getByRole('button', { name: /Start a fresh sandbox case/ }).click()]);
    await settle();
    const caseId = page.url().match(/cases\/(\d+)/)[1];
    step(`sandbox case #${caseId} created`);

    // Use the assistant once (offline or live).
    await page.getByLabel('Message to the assistant').fill('I had hives after a CT dye about ten years ago, not sure which one');
    await page.getByRole('button', { name: 'Send' }).click();
    await page.waitForSelector('text=Please confirm what the assistant understood', { timeout: 30000 });
    await settle();
    await shot('patient-chat-proposals');
    for (let i = 0; i < 6 && (await page.getByRole('button', { name: "That's right" }).count()); i++) {
        await clickAndWait(page.getByRole('button', { name: "That's right" }), '/drafts/');
        const err = await flashError();
        if (err) throw new Error('Confirming a proposal failed: ' + err);
    }
    if (await page.getByRole('button', { name: "That's right" }).count()) throw new Error('Proposals still pending after confirming');
    step('assistant proposals confirmed by the patient');

    const answers = { 'Prior reaction to contrast': 'Yes', 'History of kidney disease': 'No', 'On dialysis': 'No', Diabetes: 'No', 'Takes metformin': 'No', 'Treated high blood pressure': 'Yes', 'Possible pregnancy': 'No' };
    for (const [label, value] of Object.entries(answers)) {
        const group = page.getByRole('radiogroup', { name: label });
        if (!(await group.count())) continue;
        const radio = group.getByRole('radio', { name: value, exact: true });
        if ((await radio.getAttribute('aria-checked')) === 'true') continue;
        await clickAndWait(radio, '/intake');
    }
    await shot('patient-checklist');
    await clickAction('Submit pre-screening');
    const code = (await page.locator('p.font-mono').first().innerText()).trim();
    await shot('patient-passport');
    step(`pre-screening submitted; passport code ${code}`);

    // 2. Nurse redeems the passport (manual code) and validates.
    await page.setViewportSize({ width: 1400, height: 1000 });
    await enter('Nurse');
    await page.goto(base + '/passport/scan', { waitUntil: 'networkidle' });
    await page.getByLabel('Passport code shown under the QR').fill(code);
    await Promise.all([page.waitForURL(new RegExp(`/cases/${caseId}$`)), page.getByRole('button', { name: 'Redeem' }).click()]);
    await settle();
    step('nurse redeemed passport → nursing review');
    let guard = 0;
    while ((await page.getByRole('button', { name: 'Confirm', exact: true }).count()) && guard++ < 15) {
        await clickAndWait(page.getByRole('button', { name: 'Confirm', exact: true }), '/facts');
    }
    await page.getByRole('button', { name: 'Add Serum creatinine' }).click();
    await page.locator('#v-serum_creatinine').fill('0.9');
    await clickAndWait(page.getByRole('button', { name: 'Save with provenance' }), '/facts');
    await shot('nurse-validated');
    await clickAction('Complete nursing validation');
    step('nurse validated facts (originals preserved) and routed onward');

    // 3. Technologist selects protocol, safety check is blocked, assistant drafts escalation, human sends.
    await enter('Technologist');
    await page.waitForURL(new RegExp(`/cases/${caseId}$`));
    await page.locator('#act-select_protocol').selectOption({ label: 'CT-AP-IV — CT abdomen and pelvis with IV contrast (portal venous phase)' });
    await clickAction('Select standing protocol');
    await page.getByRole('button', { name: 'Draft with assistant' }).click();
    await page.waitForFunction(() => (document.querySelector('#act-escalate-r')?.value ?? '').length > 10, null, { timeout: 30000 });
    await shot('tech-escalation-draft');
    await clickAction('Send escalation');
    step('technologist escalated (assistant draft, human sent)');

    // 4. Radiologist records a simulated decision.
    await enter('Radiologist');
    await page.waitForURL(new RegExp(`/cases/${caseId}$`));
    await page.getByRole('radio', { name: 'Modify protocol' }).click();
    await page.locator('#act-record_decision-p').selectOption({ label: 'CT-AP-NC — CT abdomen and pelvis without contrast' });
    await page.locator('#act-record_decision-r').fill('Simulated: unclear prior reaction details; proceed without IV contrast.');
    await shot('radiologist-decision');
    await clickAction('Record decision');
    step('radiologist recorded decision with rationale and sources');

    // 5. Decision returns to the technologist; the step closes.
    await enter('Technologist');
    await page.waitForURL(new RegExp(`/cases/${caseId}$`));
    await clickAction('Acknowledge returned decision');
    await clickAction('Record acquisition (simulated)');
    await clickAction('Close case');
    await shot('tech-closed');
    const header = await page.locator('header:has(h1)').first().innerText();
    if (!/Complete/.test(header)) throw new Error('Case not complete: ' + header.slice(0, 200));
    step('decision acknowledged, simulated acquisition recorded, case complete');

    if (errors.length) throw new Error('Browser errors: ' + errors.join(' | '));
    console.log('\nE2E hero journey: PASS');
    await browser.close();
} catch (e) {
    await shot('failure').catch(() => {});
    console.error('\nE2E hero journey: FAIL —', e.message);
    await browser.close();
    process.exit(1);
}
