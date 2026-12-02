// Overlay / layering check (real browser, ISOLATED server — never production): at 320x640 and 390x844, with the
// judge guide open, the largest text size and dark mode, no floating layer (judge guide, Marie's launcher or panel)
// covers the first primary button or the focused input; no horizontal scroll; Escape closes ONLY the topmost layer
// (dialog > Marie > guide) and focus returns to the control that opened it. Also: the landing has exactly one
// "Start the guided demo" button, and the nurse never sees "Nothing for you right now. Next: Nurse."
// The server serves the last BUILT assets: run `npm run build` first.
// Usage: node scripts/overlay-check.mjs [baseUrl] [outDir]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = process.argv[3] ?? 'ui-check-output/overlay';
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(
    (p) => fs.existsSync(p),
);
const browser = await chromium.launch({ executablePath, headless: true });
let failed = 0;
const check = (ok, msg) => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}`);
    if (!ok) failed++;
};
const intersects = (a, b) => !!a && !!b && a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height;

/** Visible floating layers (fixed position) as {name, box}. Hidden or display:none layers are skipped. */
async function floatingLayers(page) {
    return page.evaluate(() => {
        const sel = {
            'judge guide': '[data-rc-guide]',
            'Marie launcher': '.marie-launcher',
            'Marie panel': '.marie-panel',
        };
        const res = [];
        for (const [name, s] of Object.entries(sel)) {
            for (const el of document.querySelectorAll(s)) {
                const cs = getComputedStyle(el);
                if (el.hidden || cs.display === 'none' || cs.visibility === 'hidden') continue;
                const r = el.getBoundingClientRect();
                if (r.width && r.height) res.push({ name, box: { x: r.x, y: r.y, width: r.width, height: r.height } });
            }
        }
        return res;
    });
}

/** Focus `locator` (the browser scrolls it into view, honoring scroll-padding) and report every layer covering it. */
async function coveredBy(page, locator, ignore = []) {
    await locator.evaluate((el) => {
        el.focus({ preventScroll: true });
        el.scrollIntoView({ block: 'nearest' });
    });
    await page.waitForTimeout(150);
    const box = await locator.boundingBox();
    const layers = await floatingLayers(page);
    return { box, hits: layers.filter((l) => !ignore.includes(l.name) && intersects(l.box, box)).map((l) => l.name) };
}

async function noHorizontalScroll(page) {
    return page.evaluate(() => {
        const vw = document.documentElement.clientWidth;
        const offenders = [...document.querySelectorAll('body *')]
            .filter((el) => el.getBoundingClientRect().right > vw + 1 && getComputedStyle(el).position !== 'fixed')
            .slice(0, 4)
            .map((el) => `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 50)}`);
        return { ok: document.documentElement.scrollWidth <= vw, scroll: document.documentElement.scrollWidth, vw, offenders };
    });
}

/** Tags the visible controls of the main area that are NOT part of a floating layer; returns how many. */
async function tagControls(page, scope = 'main#main') {
    return page.evaluate((scope) => {
        document.querySelectorAll('[data-oc-i]').forEach((el) => el.removeAttribute('data-oc-i'));
        const els = [...document.querySelectorAll(`${scope} :is(button, input, select, textarea, a[href])`)].filter((el) => {
            if (el.closest('.marie-launcher, .marie-panel, [data-rc-guide]')) return false;
            const r = el.getBoundingClientRect();
            const cs = getComputedStyle(el);
            return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden';
        });
        els.forEach((el, i) => el.setAttribute('data-oc-i', String(i)));
        return els.length;
    }, scope);
}

const activeText = (page) => page.evaluate(() => (document.activeElement?.textContent ?? '').trim().slice(0, 60));
const guideOpen = async (page) => (await page.locator('aside[aria-label="Guided demo"]').count()) > 0;

for (const [width, height] of [
    [320, 640],
    [390, 844],
]) {
    const tag = `${width}x${height}`;
    const ctx = await browser.newContext({ viewport: { width, height }, colorScheme: 'dark' });
    await ctx.addInitScript(() => {
        try {
            if (!sessionStorage.getItem('rc-overlay-init')) {
                localStorage.setItem('rc-prefs', JSON.stringify({ theme: 'dark', textSize: 'xlarge', highContrast: false, reduceMotion: true }));
                localStorage.setItem('demo-guide-open', 'true');
                localStorage.setItem('demo-guide-expanded', 'false');
                sessionStorage.setItem('rc-overlay-init', '1');
            }
        } catch {
            /* storage unavailable */
        }
    });
    const page = await ctx.newPage();

    // 1. Landing.
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const prefs = await page.evaluate(() => ({
        size: document.documentElement.dataset.textSize,
        dark: document.documentElement.classList.contains('dark'),
    }));
    check(prefs.size === 'xlarge' && prefs.dark, `${tag} landing: extra-large text and dark theme applied (size=${prefs.size} dark=${prefs.dark})`);
    const hs = await noHorizontalScroll(page);
    check(hs.ok, `${tag} landing: no horizontal scroll (scrollWidth=${hs.scroll} viewport=${hs.vw}) ${hs.ok ? '' : hs.offenders.join(' | ')}`);
    const cta = page.getByRole('button', { name: 'Start the guided demo', exact: true });
    check((await cta.count()) === 1, `${tag} landing: exactly one "Start the guided demo" button (${await cta.count()})`);
    const presetWords = await page.evaluate(() =>
        /configurable presets|workflow preset|brazilian style|american style/i.test(document.body.innerText),
    );
    check(!presetWords, `${tag} landing: no "configurable presets / workflow preset / Brazilian-American style" wording`);
    {
        const r = await coveredBy(page, cta.first());
        check(r.hits.length === 0, `${tag} landing: hero CTA not covered by a floating layer ${r.hits.join(', ')}`);
    }
    await page.screenshot({ path: `${out}/landing-${tag}.png` });

    // 2. Patient sandbox (the hero CTA starts it, with the guide open).
    await Promise.all([page.waitForURL(/\/my\/cases\/\d+/, { timeout: 30000 }), cta.first().click()]);
    await page.waitForLoadState('networkidle');
    const caseId = page.url().match(/cases\/(\d+)/)?.[1];
    check(!!caseId && (await guideOpen(page)), `${tag} patient: sandbox case #${caseId} created, guide open`);
    {
        const hs2 = await noHorizontalScroll(page);
        check(
            hs2.ok,
            `${tag} patient: no horizontal scroll (scrollWidth=${hs2.scroll} viewport=${hs2.vw}) ${hs2.ok ? '' : hs2.offenders.join(' | ')}`,
        );
        const layers = await floatingLayers(page);
        const g = layers.find((l) => l.name === 'judge guide');
        const l = layers.find((x) => x.name === 'Marie launcher');
        check(!intersects(g?.box, l?.box), `${tag} patient: Marie launcher and judge guide do not overlap`);
        const total = await tagControls(page);
        const primary = page.locator('main#main button[data-oc-i]').first();
        const r = await coveredBy(page, primary);
        check(r.hits.length === 0, `${tag} patient: first primary button not covered ${r.hits.join(', ')}`);
        // Every visible button and field in the main area, focused one by one, stays clear of the floating layers.
        const n = Math.min(total, 25);
        const covered = [];
        for (let i = 0; i < n; i++) {
            const rr = await coveredBy(page, page.locator(`[data-oc-i="${i}"]`));
            if (rr.hits.length) covered.push(`${i}:${rr.hits.join('+')}`);
        }
        check(covered.length === 0, `${tag} patient: ${n} focused controls clear of floating layers ${covered.join(' ')}`);
    }
    await page.screenshot({ path: `${out}/patient-${tag}.png` });

    // 2a. "Need help now?" dialog: Escape closes only the dialog; focus returns to its button; guide stays open.
    {
        const help = page.getByRole('button', { name: /Need help now\?/ }).first();
        await help.focus();
        await help.press('Enter');
        const dialog = page.getByRole('dialog', { name: 'Need help now?' });
        await dialog.waitFor({ state: 'visible' });
        const db = await dialog.boundingBox();
        check(!!db && db.x >= 0 && db.x + db.width <= width + 1, `${tag} help dialog fits the viewport`);
        await page.screenshot({ path: `${out}/help-${tag}.png` });
        await page.keyboard.press('Escape');
        await page.waitForTimeout(300);
        const closed = !(await dialog.isVisible());
        const focusBack = /Need help now\?/.test(await activeText(page));
        const gOpen = await guideOpen(page);
        check(
            closed && focusBack && gOpen,
            `${tag} help: Escape closes only the dialog (closed=${closed} focus=${focusBack} guideStillOpen=${gOpen})`,
        );
    }

    // 2b. Marie: opens on purpose; her input is never covered; Escape minimizes only Marie; focus to the launcher.
    {
        await page
            .getByRole('button', { name: /Ask Marie/ })
            .first()
            .click();
        const input = page.getByLabel('Message to Marie');
        await input.waitFor({ state: 'visible' });
        const r = await coveredBy(page, input, ['Marie panel']);
        check(r.hits.length === 0, `${tag} Marie: message field not covered ${r.hits.join(', ')}`);
        const send = page.locator('.marie-panel').getByRole('button', { name: 'Send' });
        if (await send.count()) {
            const rs = await coveredBy(page, send.first(), ['Marie panel']);
            check(rs.hits.length === 0, `${tag} Marie: Send button not covered ${rs.hits.join(', ')}`);
        }
        await page.screenshot({ path: `${out}/marie-${tag}.png` });
        await input.focus();
        await page.keyboard.press('Escape');
        await page.waitForTimeout(300);
        const closed = !(await input.isVisible());
        const focusBack = await page.evaluate(() => document.activeElement?.classList.contains('marie-launcher') ?? false);
        const gOpen = await guideOpen(page);
        check(
            closed && focusBack && gOpen,
            `${tag} Marie: Escape minimizes only Marie (closed=${closed} focus=${focusBack} guideStillOpen=${gOpen})`,
        );

        // Help dialog on top of an open Marie: Escape closes the dialog first, Marie stays open.
        await page
            .getByRole('button', { name: /Ask Marie/ })
            .first()
            .click();
        await input.waitFor({ state: 'visible' });
        try {
            await page
                .getByRole('button', { name: /Need help now\?/ })
                .first()
                .click({ timeout: 5000 });
            await page.getByRole('dialog', { name: 'Need help now?' }).waitFor({ state: 'visible', timeout: 5000 });
        } catch {
            check(false, `${tag} stack: "Need help now?" reachable while Marie is open`);
        }
        await page.keyboard.press('Escape');
        await page.waitForTimeout(300);
        const marieStill = await input.isVisible();
        check(marieStill, `${tag} stack: Escape on the help dialog leaves Marie open`);
        await page.keyboard.press('Escape');
        await page.waitForTimeout(300);
        check(!(await input.isVisible()) && (await guideOpen(page)), `${tag} stack: next Escape minimizes Marie, guide still open`);
    }

    // 2c. Guide: Escape closes it (it is now the topmost layer); focus returns to its toggle.
    {
        await page.keyboard.press('Escape');
        await page.waitForTimeout(300);
        const closed = !(await guideOpen(page));
        const focus = /Judge guide/.test(await activeText(page));
        check(closed && focus, `${tag} guide: Escape closes it, focus returns to "Judge guide" (closed=${closed} focus=${focus})`);
        await page.getByRole('button', { name: 'Judge guide' }).click();
    }

    // 3. Nurse on the same sandbox case (guide's "Open as Nurse" when offered, else the private sandbox team).
    {
        const openAs = page.getByRole('button', { name: /Open as Nurse/ });
        if (await openAs.count()) {
            await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/my'), { timeout: 30000 }), openAs.first().click()]);
        } else {
            await page.goto(base + '/', { waitUntil: 'networkidle' });
            await Promise.all([
                page.waitForURL((u) => u.pathname !== '/', { timeout: 30000 }),
                page.locator('#sandbox-team button', { hasText: 'Nurse' }).first().click(),
            ]);
        }
        await page.goto(`${base}/cases/${caseId}`, { waitUntil: 'networkidle' });
        const hs3 = await noHorizontalScroll(page);
        check(
            hs3.ok,
            `${tag} nurse case: no horizontal scroll (scrollWidth=${hs3.scroll} viewport=${hs3.vw}) ${hs3.ok ? '' : hs3.offenders.join(' | ')}`,
        );
        const next = await page
            .locator('#next-h')
            .innerText()
            .catch(() => '');
        check(
            !/Nothing for you right now\. Next: Nurse/i.test(next),
            `${tag} nurse case: no contradictory banner ("${next.replace(/\s+/g, ' ').slice(0, 80)}")`,
        );
        const firstAction = page.locator('main#main :is(button[data-oc-i], a[data-oc-i][href^="#"])').first();
        if ((await tagControls(page)) && (await firstAction.count())) {
            const r = await coveredBy(page, firstAction);
            check(r.hits.length === 0, `${tag} nurse case: first action not covered ${r.hits.join(', ')}`);
        }
        await page.screenshot({ path: `${out}/nurse-${tag}.png` });
    }
    await ctx.close();
}

// 4. Nurse banner on the shared seeded cases (some wait for nursing verification): never "Nothing for you… Next: Nurse".
{
    const ctx = await browser.newContext({ viewport: { width: 390, height: 844 } });
    await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('#demo div.rounded-lg.border').first();
    await Promise.all([page.waitForURL((u) => u.pathname !== '/', { timeout: 30000 }), card.locator('button', { hasText: 'Nurse' }).first().click()]);
    await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
    const hrefs = [...new Set(await page.locator('a[href*="/cases/"]').evaluateAll((as) => as.map((a) => a.getAttribute('href'))))]
        .filter((h) => /\/cases\/\d+$/.test(h))
        .slice(0, 8);
    let bad = [];
    let review = 0;
    for (const h of hrefs) {
        await page.goto(h.startsWith('http') ? h : base + h, { waitUntil: 'networkidle' });
        const next = (
            await page
                .locator('#next-h')
                .innerText()
                .catch(() => '')
        ).replace(/\s+/g, ' ');
        if (/Nothing for you right now\. Next: Nurse/i.test(next)) bad.push(h);
        if (/Review patient screening/.test(next)) {
            review++;
            // The first panel of the work area (right after the "Next step" line) must be the checklist.
            const first = await page.evaluate(
                () =>
                    document
                        .querySelector('section[aria-labelledby="next-h"]')
                        ?.nextElementSibling?.firstElementChild?.getAttribute('aria-labelledby') ?? null,
            );
            if (first !== 'facts-h' && first !== 'urgent-h') bad.push(`${h} (checklist not first: ${first})`);
        }
    }
    check(bad.length === 0, `shared nurse: ${hrefs.length} cases, ${review} with "Review patient screening", no contradiction ${bad.join(' ')}`);
    await ctx.close();
}

await browser.close();
console.log(failed ? `\n${failed} check(s) failed` : '\nAll overlay/layering checks passed');
process.exit(failed ? 1 : 0);
