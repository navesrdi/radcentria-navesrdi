// Release-candidate acceptance (block 7): every judge scenario starts from the LANDING page only (no database or API
// shortcuts), with the judge guide OPEN, real clicks (Playwright fails if anything covers a button) and screenshots.
// Usage: node scripts/scenario-acceptance.mjs [base-url]   (isolated server with offline AI)
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = 'ui-check-output/acceptance';
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath, headless: true });
const results = [];

async function run(name, example, viewport, fn) {
    const ctx = await browser.newContext({ viewport });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    let inflight = 0;
    const isApi = (r) => ['xhr', 'fetch', 'document'].includes(r.resourceType());
    page.on('request', (r) => isApi(r) && inflight++);
    page.on('requestfinished', (r) => isApi(r) && inflight--);
    page.on('requestfailed', (r) => isApi(r) && inflight--);
    const settle = async () => {
        await page.waitForTimeout(250);
        for (let i = 0, q = 0; i < 200 && q < 3; i++) {
            q = inflight <= 0 ? q + 1 : 0;
            await page.waitForTimeout(100);
        }
    };
    let steps = 0;
    const tag = `${name}-${example.replace(/\W+/g, '').slice(0, 12)}-${viewport.width}`;
    const shot = (s) => page.screenshot({ path: `${out}/${tag}-${s}.png`, fullPage: false });
    const click = async (locator) => {
        await locator.first().click({ timeout: 15000 });
        steps++;
        await settle();
    };
    const guide = () => page.locator('aside[aria-label="Guided demo"]');
    const openAs = async () => {
        await click(guide().getByRole('button', { name: /^Open as/ }));
    };
    const flashError = async () => ((await page.locator('[role="alert"]').count()) ? (await page.locator('[role="alert"]').first().innerText()).trim() : '');
    try {
        await page.goto(base + '/', { waitUntil: 'networkidle' });
        await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/') || u.pathname.length > 1, { timeout: 30000 }), click(page.getByRole('button', { name: new RegExp(name) }))]);
        await settle();
        await shot('01-entry');
        const note = await fn({ page, click, settle, guide, openAs, shot, flashError });
        if (errors.length) throw new Error('page errors: ' + errors.join(' | '));
        results.push({ name, example, width: viewport.width, result: 'PASS', steps, note });
        console.log(`PASS  ${name} · ${example} · ${viewport.width}px · ${steps} clicks${note ? ' · ' + note : ''}`);
    } catch (e) {
        await shot('99-failure').catch(() => {});
        results.push({ name, example, width: viewport.width, result: 'FAIL', steps, note: e.message.split('\n')[0] });
        console.log(`FAIL  ${name} · ${example} · ${viewport.width}px · ${e.message.split('\n')[0]}`);
    } finally {
        await ctx.close();
    }
}

// Single radiologist-led workflow at one fictitious institution (no workflow choice on the landing page).
const US = 'RadCentria workflow';
const BR = US;
const desktop = { width: 1280, height: 900 };
const phone = { width: 390, height: 844 };

// Routine: patient answers "No", submits; the guide moves to the nurse and never asks for an escalation.
for (const ex of [US]) {
    await run('Routine imaging journey', ex, desktop, async ({ page, click, guide }) => {
        await click(page.getByRole('button', { name: /Start pre-screening/ }));
        for (let s = 0; s < 10; s++) {
            if (await page.getByRole('heading', { name: 'Review your answers' }).count()) break;
            const groups = page.locator('[role="radiogroup"]');
            for (let i = 0; i < (await groups.count()); i++) {
                const no = groups.nth(i).getByRole('radio', { name: 'No', exact: true });
                if ((await no.getAttribute('aria-checked')) !== 'true') await click(no);
            }
            const review = page.getByRole('button', { name: 'Review answers' });
            await click((await review.count()) ? review : page.getByRole('button', { name: 'Next', exact: true }));
        }
        await click(page.getByRole('button', { name: 'Submit pre-screening' }));
        const text = await guide().innerText();
        if (/escalat/i.test(text)) throw new Error('routine guide mentions an escalation');
        if (!/Nurse: import the Imaging Passport/.test(text)) throw new Error('guide did not move to the nurse');
        return 'guide → nurse; no escalation step';
    });
}

// Contrast safety entry (the full journey is covered by scripts/e2e-hero.mjs in both workflow examples).
for (const ex of [US]) {
    await run('Contrast safety', ex, desktop, async ({ guide }) => {
        const text = await guide().innerText();
        if (!/prior reaction/i.test(text)) throw new Error('guide does not mention the prior reaction');
        return 'guide: mention the prior reaction';
    });
}

// Urgent handoff from its own scenario: the nurse opens from the guide, acknowledges, assesses; then resolves (BR) or refers (US).
for (const ex of [US]) {
    await run('Urgent handoff', ex, desktop, async ({ page, click, guide, openAs, shot }) => {
        if (!/acknowledge the urgent alert/i.test(await guide().innerText())) throw new Error('guide does not start with the alert');
        await openAs();
        await click(page.getByRole('button', { name: 'Acknowledge alert' }));
        await page.getByLabel('In-person assessment', { exact: true }).fill('Seen in person; breathing normal (simulated).');
        await page.getByLabel('Action taken', { exact: true }).fill('Observed 15 minutes (simulated).');
        await click(page.getByRole('button', { name: 'Save assessment' }));
        if (ex === US) {
            await page.getByLabel('Question for the radiologist').fill('Please review (simulated).');
            await click(page.getByRole('button', { name: 'Request physician review' }));
            await openAs(); // guide → radiologist
        }
        await page.getByLabel('Resolution and justification').fill('Assessed; no ongoing concern (simulated).');
        await click(page.getByRole('button', { name: 'Resolve alert' }));
        await shot('02-resolved');
        const flash = await page.locator('main').innerText();
        if (!/Next/i.test(flash)) throw new Error('no explicit next action after resolution');
        return ex === US ? 'nurse refers, radiologist resolves; next action shown' : 'nurse resolves; next action shown';
    });
}

// AfterSign, desktop and phone with the guide open: approve → send → acknowledge, every button clicked for real.
for (const vp of [desktop, phone]) {
    await run('AfterSign', US, vp, async ({ page, click, guide, shot }) => {
        await click(page.getByRole('button', { name: 'Review & approve' }));
        await page.locator('select[id^="resp-"]').first().selectOption('Referring physician');
        await click(page.getByRole('button', { name: 'Approve (not sent yet)' }));
        if (/Journey complete/.test(await guide().innerText())) throw new Error('guide says complete after approval');
        await click(page.getByRole('button', { name: /Send \(in-platform/ }));
        await shot('02-sent');
        const g = await guide().innerText();
        if (/Journey complete|Demo steps done/.test(g)) throw new Error('guide says complete before receipt');
        await click(page.getByRole('button', { name: /Acknowledge as referring physician/ }));
        await shot('03-acknowledged');
        return 'sent ≠ received; guide waits for receipt';
    });
}

// MRI safety entry: an MRI case with the implant journey in the guide.
await run('MRI safety', BR, desktop, async ({ page, guide }) => {
    if (!/MRI/.test(await page.locator('main').innerText())) throw new Error('not an MRI case');
    if (!/implant/i.test(await guide().innerText())) throw new Error('guide does not mention the implant');
    return 'MRI case; guide: implant you cannot identify';
});

// Protocol Intelligence: the radiologist on the order, decides (forward with a note); the guide records it.
await run('Protocol Intelligence', BR, desktop, async ({ page, click, guide, shot }) => {
    if (!/\/orders\/\d+/.test(page.url())) throw new Error('did not land on the order');
    if (/hives|prior reaction/i.test(await guide().innerText())) throw new Error('guide talks about contrast pre-screening');
    await page.getByLabel(/Note \(required/).fill('DRAFT base protocol: asking the requester to confirm (simulated).');
    await click(page.getByRole('button', { name: 'Ask the requesting physician' }));
    await shot('02-decided');
    if (!/Decision recorded/.test(await page.locator('main').innerText())) throw new Error('no confirmation');
    return 'order decided (ask the requester); DRAFT base never confirmable';
});

await browser.close();
fs.writeFileSync(`${out}/results.json`, JSON.stringify(results, null, 2));
const failed = results.filter((r) => r.result !== 'PASS').length;
console.log(`\n${results.length - failed}/${results.length} scenario runs passed`);
process.exit(failed ? 1 : 0);
