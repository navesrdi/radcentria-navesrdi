// End-to-end hero journey in a real browser (system Chrome via playwright-core), for both workflow presets.
// Standing protocol (São Paulo): patient -> passport -> nurse -> technologist protocols, safety check blocked,
//   assistant-drafted escalation -> radiologist decides -> technologist acknowledges, acquires, closes.
// Physician-first (US): patient -> passport -> nurse -> radiologist records an explicit exception decision
//   (a routine assignment is blocked when screening flags exist) -> technologist acknowledges, acquires, closes.
// Usage: node scripts/e2e-hero.mjs [baseUrl] [outDir] [sp|us|both]
import { chromium } from 'playwright-core';
import fs from 'node:fs';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const outRoot = process.argv[3] ?? 'ui-check-output/e2e';
const which = process.argv[4] ?? 'both';
const presets = { sp: 'Brazilian Medical Center', us: 'US Medical Center' };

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
let failed = 0;

for (const key of which === 'both' ? ['sp', 'us'] : [which]) {
const hospital = presets[key];
const out = `${outRoot}/${key}`;
fs.mkdirSync(out, { recursive: true });
console.log(`
### ${hospital}`);
const ctx = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
let n = 0;
const shot = async (name) => page.screenshot({ path: `${out}/${String(++n).padStart(2, '0')}-${name}.png` });
// Track XHR/fetch in flight: waitForLoadState('networkidle') ignores requests made after the page load.
let inflight = 0;
const isApi = (r) => ['xhr', 'fetch', 'document'].includes(r.resourceType());
page.on('request', (r) => isApi(r) && inflight++);
page.on('requestfinished', (r) => isApi(r) && inflight--);
page.on('requestfailed', (r) => isApi(r) && inflight--);
// Give the click's request time to start, then wait until no request has been in flight for 300 ms.
const settle = async () => {
    await page.waitForTimeout(300);
    let quiet = 0;
    for (let i = 0; i < 200 && quiet < 3; i++) {
        quiet = inflight <= 0 ? quiet + 1 : 0;
        await page.waitForTimeout(100);
    }
    await page.waitForTimeout(150);
};
const step = (msg) => console.log(`• ${msg}`);
const flashError = async () => {
    const a = page.locator('[role="alert"]');
    return (await a.count()) ? (await a.first().innerText()).trim() : null;
};

// Enter as one of the visitor's private sandbox identities (sandbox isolation: the shared team can't open the case).
async function enter(role) {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const team = page.locator('#sandbox-team');
    await Promise.all([page.waitForURL((u) => u.pathname !== '/'), team.locator('button', { hasText: role }).first().click()]);
    await settle();
}

// Click and wait for the resulting POST and the page reload that follows it.
async function clickAndWait(locator, urlPart) {
    const btn = locator.first();
    await btn.waitFor({ state: 'visible' });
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
    // Wait for the assistant's reply (offline or live); proposals are optional with a live model.
    await page.waitForFunction(() => document.querySelectorAll('ol[aria-live="polite"] > li').length >= 2 && !document.querySelector('[aria-label="Assistant steps"] .animate-pulse'), null, { timeout: 90000 });
    await settle();
    await shot('patient-chat-proposals');
    for (let i = 0; i < 6 && (await page.getByRole('button', { name: "That's right" }).count()); i++) {
        await clickAndWait(page.getByRole('button', { name: "That's right" }), '/drafts/');
        const err = await flashError();
        if (err) throw new Error('Confirming a proposal failed: ' + err);
    }
    if (await page.getByRole('button', { name: "That's right" }).count()) throw new Error('Proposals still pending after confirming');
    step('assistant replied; any proposals confirmed by the patient');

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
    // A new lab needs an explicit collection date (no silent default to today).
    await page.locator('#d-serum_creatinine').fill(new Date(Date.now() - 2 * 86400000).toISOString().slice(0, 10));
    await clickAndWait(page.getByRole('button', { name: 'Save with provenance' }), '/facts');
    await shot('nurse-validated');
    await clickAction('Complete nursing validation');
    step('nurse validated facts (originals preserved) and routed onward');

    if (key === 'sp') {
        // 3. Technologist selects protocol, safety check is blocked, assistant drafts escalation, human sends.
        await enter('Technologist');
        await page.waitForURL(new RegExp(`/cases/${caseId}$`));
        await page.locator('#act-select_protocol').selectOption({ label: 'CT-AP-IV — CT abdomen and pelvis with IV contrast (portal venous phase)' });
        await clickAction('Select standing protocol');
        await page.getByRole('button', { name: 'Draft with assistant' }).click();
        await page.waitForFunction(() => (document.querySelector('#act-escalate-r')?.value ?? '').length > 10, null, { timeout: 90000 });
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

        // 6. AfterSign: radiologist signs a synthetic report; the drafted recommendation is reviewed, approved and sent;
        //    the referring physician (simulated demo inbox) and the patient acknowledge it.
        await enter('Radiologist');
        await page.waitForURL(new RegExp(`/cases/${caseId}$`));
        await page.getByRole('button', { name: 'Insert synthetic demo report' }).click();
        await clickAction('Sign final report (simulated)');
        await page.getByRole('button', { name: 'Review & approve' }).first().click();
        await page.locator('select[id^="rcp-"]').first().selectOption('both');
        await page.locator('select[id^="resp-"]').first().selectOption('Referring physician');
        await clickAction('Approve (not sent yet)');
        await clickAction('Send (in-platform');
        await shot('aftersign-sent');
        step('AfterSign: report signed, drafted recommendation approved and sent in-platform');
        await enter('Nurse');
        await page.goto(base + '/aftersign', { waitUntil: 'networkidle' });
        await clickAction('Acknowledge as referring physician (simulated)');
        await enter('Patient');
        await page.waitForURL(/\/my\/cases\/\d+/);
        await clickAction('I have read this');
        await shot('aftersign-patient-ack');
        if (!(await page.getByText('You confirmed you read this').count())) throw new Error('Patient acknowledgment not shown');
        step('AfterSign: physician (simulated) and patient acknowledged; follow-up tracked');

    } else {
        // 3. Physician-first: screening flags exist, so a routine assignment is blocked; the radiologist records an
        //    explicit decision (approve CT-AP-IV) with a rationale.
        await enter('Radiologist');
        await page.waitForURL(new RegExp(`/cases/${caseId}$`));
        await page.getByRole('radio', { name: 'Approve' }).click();
        await page.locator('#act-record_decision-p').selectOption({ label: 'CT-AP-IV — CT abdomen and pelvis with IV contrast (portal venous phase)' });
        await page.locator('#act-record_decision-r').fill('Simulated: prior mild reaction history reviewed; proceed with CT-AP-IV per local policy.');
        await shot('radiologist-decision');
        await clickAction('Record decision');
        step('radiologist recorded an explicit decision with rationale');

        // 4. Technologist acknowledges the returned decision; acquire and close.
        await enter('Technologist');
        await page.waitForURL(new RegExp(`/cases/${caseId}$`));
        await clickAction('Acknowledge returned decision');
        await clickAction('Record acquisition (simulated)');
        await clickAction('Close case');
        await shot('tech-closed');
        const header = await page.locator('header:has(h1)').first().innerText();
        if (!/Complete/.test(header)) throw new Error('Case not complete: ' + header.slice(0, 200));
        step('decision acknowledged, simulated acquisition recorded, case complete');

    }

    if (errors.length) throw new Error('Browser errors: ' + errors.join(' | '));
    console.log(`E2E ${hospital}: PASS`);
    await ctx.close();
} catch (e) {
    await shot('failure').catch(() => {});
    console.error(`E2E ${hospital}: FAIL —`, e.message);
    failed++;
    await ctx.close();
}
}

await browser.close();
console.log(failed ? `\n${failed} journey(s) failed` : '\nAll E2E journeys passed');
process.exit(failed ? 1 : 0);
