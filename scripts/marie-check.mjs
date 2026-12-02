// Marie presentation check (AI offline, isolated server): a nurse asks Marie on a case with open findings; the
// default view must show a direct answer with next actions, while model, run id, rule codes and tool steps stay
// behind "Why this guidance?" / "Technical audit". Screenshots in ui-check-output/marie/.
// Usage: node scripts/marie-check.mjs [base-url] [locale]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const locale = process.argv[3] ?? 'en';
const out = 'ui-check-output/marie';
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(
    (p) => fs.existsSync(p),
);
const browser = await chromium.launch({ executablePath, headless: true });
const ctx = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
const fail = (m) => {
    throw new Error(m);
};
try {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: 'RadCentria Medical Center' });
    await Promise.all([page.waitForURL((u) => u.pathname !== '/'), card.locator('button').filter({ hasText: 'Nurse' }).first().click()]);
    await page.waitForLoadState('networkidle');
    await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
    // The worked example is "in progress with others" for the nurse: that section starts collapsed.
    await page.evaluate(() => document.querySelectorAll('details').forEach((d) => (d.open = true)));
    await Promise.all([
        page.waitForURL(/\/cases\/\d+$/),
        page
            .getByRole('link', { name: /Alex Placeholder|Beatriz Amostra/ })
            .first()
            .click(),
    ]);
    await page.waitForLoadState('networkidle');
    if (locale !== 'en') {
        // Switch language in the app header (the preference persists in the session).
        await Promise.all([page.waitForResponse((r) => r.request().method() !== 'GET'), page.locator('header select').first().selectOption(locale)]);
        await page.reload({ waitUntil: 'networkidle' });
    }
    // Marie lives in the "Marie" tab of the workspace (one click from the header).
    await page.getByRole('tab', { name: /^Marie$/ }).click();
    const panel = page.locator('section[aria-labelledby="agent-h"]');
    await panel.locator('textarea').fill(locale === 'pt-BR' ? 'O que ainda falta verificar?' : 'What still needs verification before routing?');
    const before = await panel.locator('[data-marie-answer]').count();
    await panel.locator('button[type="submit"]').click();
    await page.waitForFunction((n) => document.querySelectorAll('section[aria-labelledby="agent-h"] [data-marie-answer]').length > n, before, {
        timeout: 60000,
    });
    await page.waitForTimeout(800);
    await panel.locator('[data-marie-answer]').last().scrollIntoViewIfNeeded();
    await panel.screenshot({ path: `${out}/nurse-answer-${locale}.png` });
    const answerText = await panel.locator('[data-marie-answer]').last().innerText();
    if (locale === 'pt-BR' && !/Próximo passo|Revisão humana/.test(answerText)) fail('Answer chrome not in Portuguese');
    const visible = await panel.locator('[data-marie-answer]').last().innerText();
    for (const leak of ['claude-', 'run #', 'renal.', 'safety.', 'Read case facts', 'Evaluated rule set', 'Answer ready', 'schema']) {
        if (visible.includes(leak)) fail(`Technical detail visible by default: "${leak}"`);
    }
    await panel
        .getByText(/Why this guidance|Por que esta orientação|Por qué esta orientación/)
        .last()
        .click();
    await panel
        .getByText(/Technical audit|Auditoria técnica|Auditoría técnica/)
        .last()
        .click();
    await panel.screenshot({ path: `${out}/nurse-answer-expanded-${locale}.png` });
    if (errors.length) fail('Page errors: ' + errors.join(' | '));
    console.log(`Marie presentation (${locale}): PASS`);
} catch (e) {
    console.error('FAIL ' + e.message);
    await page.screenshot({ path: `${out}/failure-${locale}.png`, fullPage: true }).catch(() => {});
    process.exitCode = 1;
} finally {
    await browser.close();
}
