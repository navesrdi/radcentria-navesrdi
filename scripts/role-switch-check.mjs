// Judge role-switch check (P0, real browser, ISOLATED server): one sandbox case followed through every role via the
// judge guide and the landing team list, in both presets. Fails on any 403/419/500 response, any "Forbidden" page,
// a lost sandbox, or a different patient. Also: refresh after a switch, two tabs, and two simultaneous visitors.
// Usage: node scripts/role-switch-check.mjs [base-url]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const exe = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath: exe, headless: true });
let failed = 0;
const check = (ok, msg) => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}`);
    if (!ok) failed++;
};

async function visitor(hospital, label) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
    const page = await ctx.newPage();
    const bad = [];
    page.on('response', (r) => {
        if (r.status() >= 400) bad.push(`${r.status()} ${new URL(r.url()).pathname}`);
    });
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: hospital });
    await Promise.all([page.waitForURL(/\/my\/cases\/\d+/), card.getByRole('button', { name: /Start a fresh sandbox case/ }).click()]);
    await page.waitForLoadState('networkidle');
    const caseId = page.url().match(/cases\/(\d+)/)[1];
    // Let the patient page poll at least once (polling during a switch is a known risk).
    await page.waitForTimeout(11000);
    return { ctx, page, bad, caseId, label };
}

// Switch through the sandbox team on the demo home (the guide only offers the role of the CURRENT step).
async function viaGuide(v, roleLabel) {
    await v.page.goto(base + '/', { waitUntil: 'networkidle' });
    const btn = v.page.locator('#sandbox-team button', { hasText: roleLabel }).first();
    if (!(await btn.count())) return check(false, `${v.label}: sandbox team offers ${roleLabel}`);
    const moved = await Promise.all([v.page.waitForURL((u) => u.pathname !== '/', { timeout: 15000 }), btn.click()]).then(() => true, () => false);
    if (!moved) return check(false, `${v.label}: switch to ${roleLabel} did not leave the demo home [${v.bad.join(', ')}] (${(await v.page.locator('[role=alert], .text-red-800').allInnerTexts()).join(' | ').slice(0, 160)})`);
    await v.page.waitForLoadState('networkidle');
    await v.page.waitForTimeout(1500);
    const forbidden = await v.page.getByText(/^403|Forbidden|This action is unauthorized/i).count();
    check(forbidden === 0 && v.bad.length === 0, `${v.label}: guide → ${roleLabel} without Forbidden (${v.page.url().replace(base, '')}) ${v.bad.join(', ')}`);
    v.bad.length = 0;
}

for (const hospital of ['Brazilian Medical Center', 'US Medical Center']) {
    const a = await visitor(hospital, `${hospital.split(' ')[0]} A`);
    for (const r of ['Nurse', 'Technologist', 'Radiologist', 'Patient', 'Radiologist', 'Technologist', 'Nurse', 'Patient', 'Admin']) await viaGuide(a, r);
    // Stale tab: a patient tab left open keeps polling after the switch → moved to the current view, not stuck.
    await viaGuide(a, 'Patient');
    const stale = await a.ctx.newPage();
    await stale.goto(a.page.url(), { waitUntil: 'networkidle' });
    await viaGuide(a, 'Nurse');
    await stale.waitForTimeout(12000);
    const alerts = (await stale.locator('[role=alert],[role=status]').allInnerTexts()).join(' | ');
    check(!/\/my\/cases\//.test(stale.url()) && /another role/.test(alerts), `${a.label}: stale patient tab moved to the current view with a message (${stale.url().replace(base, '')}; ${alerts.slice(0, 120)})`);
    await stale.close();
    // Back button / old link as the nurse: HTTP 403 but a useful page with a way out.
    const back = await a.page.goto(`${base}/my/cases/${a.caseId}`, { waitUntil: 'networkidle' });
    check(back.status() === 403 && (await a.page.getByRole('link', { name: /Go to my current view/ }).count()) > 0, `${a.label}: old patient link shows the recovery page (HTTP ${back.status()})`);
    a.bad.length = 0;
    // Refresh after a switch, and a second tab of the same session.
    await viaGuide(a, 'Nurse');
    await a.page.reload({ waitUntil: 'networkidle' });
    check(a.bad.length === 0, `${a.label}: refresh after switch`);
    const tab2 = await a.ctx.newPage();
    await tab2.goto(base + '/worklist', { waitUntil: 'networkidle' });
    check((await tab2.getByText(/Forbidden/).count()) === 0, `${a.label}: second tab opens the worklist`);
    const sandboxLink = await tab2.locator(`a[href$="/cases/${a.caseId}"]`).count();
    check(sandboxLink > 0, `${a.label}: same sandbox case visible to the sandbox nurse`);
    // Two simultaneous visitors: B can never open A's case.
    const b = await visitor(hospital, `${hospital.split(' ')[0]} B`);
    await viaGuide(b, 'Nurse');
    const r = await b.page.goto(`${base}/cases/${a.caseId}`, { waitUntil: 'networkidle' });
    check(r.status() === 403 || r.status() === 404, `${hospital}: visitor B cannot open visitor A's case (HTTP ${r.status()})`);
    await a.ctx.close();
    await b.ctx.close();
}
await browser.close();
console.log(failed ? `\n${failed} check(s) failed` : '\nRole switching: all checks passed');
process.exit(failed ? 1 : 0);
