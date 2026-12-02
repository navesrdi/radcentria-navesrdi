// Language selector check (real browser, ISOLATED server): switching EN → PT → ES → EN updates the page text,
// <html lang> and the selector itself, survives a reload and a role switch, works on public, patient and staff
// pages, and never navigates away from the current page. Usage: node scripts/lang-check.mjs [base-url]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
// --public-only: landing checks only (safe against production: no sandbox is created, nothing is written).
const publicOnly = process.argv.includes('--public-only');
const exe = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath: exe, headless: true });
let failed = 0;
const check = (ok, msg) => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}`);
    if (!ok) failed++;
};
const expectText = { en: 'Intelligence at the Center of Imaging Care', 'pt-BR': 'Inteligência no centro do cuidado em imagem', 'es-419': 'Inteligencia en el centro de la atención en imagen' };

async function pick(page, code) {
    const select = page.getByRole('combobox', { name: /Language|Idioma/ }).first();
    const before = page.url();
    await select.selectOption(code);
    await page.waitForFunction((c) => document.documentElement.lang === c, code, { timeout: 8000 }).catch(() => {});
    await page.waitForLoadState('networkidle');
    return { lang: await page.evaluate(() => document.documentElement.lang), value: await select.inputValue(), sameUrl: page.url() === before };
}

for (const width of [1280, 320]) {
    const ctx = await browser.newContext({ viewport: { width, height: 900 } });
    await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    for (const code of ['pt-BR', 'es-419', 'en']) {
        const r = await pick(page, code);
        const title = await page.locator('h1').first().innerText();
        check(r.lang === code && r.value === code && r.sameUrl && title.includes(expectText[code]), `landing ${width}px → ${code} (lang=${r.lang}, select=${r.value}, h1 ok=${title.includes(expectText[code])})`);
    }
    await pick(page, 'pt-BR');
    await page.reload({ waitUntil: 'networkidle' });
    check((await page.evaluate(() => document.documentElement.lang)) === 'pt-BR', `landing ${width}px: Portuguese kept after reload`);
    if (publicOnly) {
        check(errors.length === 0, `no page errors (${errors.join(' | ').slice(0, 120)})`);
        await ctx.close();
        continue;
    }
    // Patient portal (sandbox) and a staff page.
    const card = page.locator('div.rounded-lg.border', { hasText: 'RadCentria Medical Center' });
    await Promise.all([page.waitForURL(/\/my\/cases\/\d+/), card.getByRole('button', { name: /sandbox|Sandbox/ }).first().click()]);
    await page.waitForLoadState('networkidle');
    check((await page.evaluate(() => document.documentElement.lang)) === 'pt-BR', `patient ${width}px: language kept after entering`);
    const r1 = await pick(page, 'es-419');
    check(r1.lang === 'es-419' && r1.sameUrl && (await page.getByText('Hola,').count()) > 0, `patient ${width}px → es-419 in place`);
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const team = page.locator('#sandbox-team');
    await Promise.all([page.waitForURL((u) => u.pathname !== '/'), team.locator('button', { hasText: /Enfermer/ }).first().click()]);
    await page.waitForLoadState('networkidle');
    check((await page.evaluate(() => document.documentElement.lang)) === 'es-419', `staff ${width}px: language kept across role switch`);
    const r2 = await pick(page, 'en');
    check(r2.lang === 'en' && r2.sameUrl, `staff ${width}px → en in place`);
    check(errors.length === 0, `no page errors (${errors.join(' | ').slice(0, 120)})`);
    await ctx.close();
}
await browser.close();
console.log(failed ? `\n${failed} check(s) failed` : '\nLanguage selector: all checks passed');
process.exit(failed ? 1 : 0);
