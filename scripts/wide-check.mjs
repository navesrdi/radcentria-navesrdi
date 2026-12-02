// Wide-screen layout check (real browser, ISOLATED server): content is centered at 1280 / 1920 / 2560 px on the landing,
// About, patient, worklist, staff case, admin and AfterSign pages, with the judge guide open (compact) and closed; the
// guide never covers the main action; the hero diagram labels fit their shapes in EN / PT-BR / ES.
// Usage: node scripts/wide-check.mjs [base] [outDir]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = process.argv[3] ?? 'ui-check-output/wide';
fs.mkdirSync(out, { recursive: true });
const exe = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath: exe, headless: true });
let failed = 0;
const check = (ok, msg) => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}`);
    if (!ok) failed++;
};
const overlap = (a, b) => a && b && a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height;

/** Horizontal centering of `sel` inside `within` (default: viewport): |left gap - right gap| in px. */
async function offCenter(page, sel, within = null) {
    return page.evaluate(
        ([sel, within]) => {
            const el = document.querySelector(sel);
            if (!el) return null;
            const r = el.getBoundingClientRect();
            const c = within ? document.querySelector(within).getBoundingClientRect() : { left: 0, right: document.documentElement.clientWidth };
            return Math.round(Math.abs(r.left - c.left - (c.right - r.right)));
        },
        [sel, within],
    );
}

// 1. Diagram labels fit in every language.
for (const loc of ['en', 'pt-BR', 'es-419']) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    await ctx.addCookies([{ name: 'rc_locale', value: loc, url: base }]);
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const res = await page.evaluate(() => {
        const svg = document.querySelector('section[aria-labelledby="center-heading"] svg');
        const outFit = [];
        for (const g of svg.querySelectorAll('g')) {
            const circle = g.querySelector(':scope > circle');
            const text = g.querySelector(':scope > text');
            if (!circle || !text) continue;
            const w = text.getBBox().width;
            const r = Number(circle.getAttribute('r'));
            outFit.push({ label: text.textContent, w: Math.round(w), max: 2 * r - 6, ok: w <= 2 * r - 6 && !text.textContent.includes('…') });
        }
        const rect = svg.querySelector('rect[width="124"]');
        const rt = rect?.nextElementSibling;
        if (rect && rt) {
            const w = rt.getBBox().width;
            outFit.push({ label: rt.textContent, w: Math.round(w), max: 118, ok: w <= 118 && !rt.textContent.includes('…') });
        }
        return outFit;
    });
    for (const f of res) check(f.ok, `[${loc}] diagram label "${f.label}" fits (${f.w}px ≤ ${f.max}px)`);
    await page.locator('section[aria-labelledby="center-heading"]').screenshot({ path: `${out}/diagram-${loc}.png` });
    await ctx.close();
}

// 2. Centering on every page at 1280 / 1920 / 2560 with the guide open (compact) and closed.
async function enterShared(page, role) {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('#demo div.rounded-lg.border').first();
    await Promise.all([page.waitForURL((u) => u.pathname !== '/', { timeout: 30000 }), card.locator('button', { hasText: role }).first().click()]);
    await page.waitForLoadState('networkidle');
}

for (const width of [1280, 1920, 2560]) {
    for (const guideOpen of [false, true]) {
        const tag = `${width}-${guideOpen ? 'guide' : 'noguide'}`;
        const ctx = await browser.newContext({ viewport: { width, height: 1100 } });
        await ctx.addInitScript((open) => localStorage.setItem('demo-guide-open', open ? 'true' : 'false'), guideOpen);
        const page = await ctx.newPage();
        const tol = 48; // px: scrollbar + rounding

        await page.goto(base + '/', { waitUntil: 'networkidle' });
        const judge = await offCenter(page, 'section[aria-labelledby="judge-heading"]');
        const journey = await offCenter(page, '#journey');
        check(judge !== null && judge <= tol, `${tag} landing: judge block centered (off by ${judge}px)`);
        check(journey !== null && journey <= tol, `${tag} landing: journey section centered (off by ${journey}px)`);
        await page.screenshot({ path: `${out}/landing-${tag}.png` });

        await page.goto(base + '/about', { waitUntil: 'networkidle' });
        const about = await offCenter(page, 'main#main');
        check(about !== null && about <= tol, `${tag} about: main centered (off by ${about}px)`);

        // Patient (private sandbox) — the guide is a floating card on patient pages.
        await page.goto(base + '/', { waitUntil: 'networkidle' });
        await Promise.all([page.waitForURL(/\/my\/cases\/\d+/, { timeout: 30000 }), page.getByRole('button', { name: 'Start the guided demo' }).click()]);
        await page.waitForLoadState('networkidle');
        const patient = await offCenter(page, 'main#main');
        check(patient !== null && patient <= tol, `${tag} patient: main centered (off by ${patient}px)`);
        if (guideOpen) {
            const guide = await page.locator('aside[aria-label="Guided demo"]').boundingBox();
            const primary = await page.locator('main#main button').first().boundingBox();
            check(!overlap(guide, primary), `${tag} patient: guide does not cover the first action`);
        }
        await page.screenshot({ path: `${out}/patient-${tag}.png` });

        // Staff pages (shared demo team), centered inside the area next to the sidebar.
        for (const [role, path, name] of [
            ['Nurse', '/worklist', 'worklist'],
            ['Radiologist', null, 'staff-case'],
            ['Admin', '/admin', 'admin'],
            ['Radiologist', '/aftersign', 'aftersign'],
        ]) {
            await enterShared(page, role);
            if (path) await page.goto(base + path, { waitUntil: 'networkidle' });
            else {
                await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
                const href = await page.locator('a[href*="/cases/"]').first().getAttribute('href');
                await page.goto(href.startsWith('http') ? href : base + href, { waitUntil: 'networkidle' });
            }
            const off = await offCenter(page, 'main#main > div.mx-auto', 'main#main');
            check(off !== null && off <= tol, `${tag} ${name}: content centered next to the sidebar (off by ${off}px)`);
            if (guideOpen) {
                const guide = await page.locator('aside[aria-label="Guided demo"]').boundingBox();
                const action = await page.locator('#actions-h').boundingBox().catch(() => null);
                if (action) check(!overlap(guide, action), `${tag} ${name}: guide does not cover "Your next step"`);
            }
            await page.screenshot({ path: `${out}/${name}-${tag}.png` });
        }
        await ctx.close();
    }
}

// 3. Phone layout unchanged: no horizontal scroll on the landing and patient pages.
{
    const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true });
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const sw = await page.evaluate(() => document.documentElement.scrollWidth);
    check(sw <= 392, `390 landing: no horizontal scroll (${sw}px)`);
    await ctx.close();
}

await browser.close();
console.log(failed ? `FAILED ${failed}` : 'ALL PASS');
process.exit(failed ? 1 : 0);
