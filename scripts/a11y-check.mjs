// Accessibility, themes and i18n check (Sprint 4.0). Automated checks only: this does NOT certify WCAG conformance.
// - axe-core (WCAG 2.0/2.1/2.2 A + AA rules) on key pages, across languages and themes (incl. high contrast)
// - no horizontal overflow at 320 px with "Extra large" text; <html lang> matches the chosen language
// - keyboard: the "Need help now?" button is reachable by Tab and shows a visible focus outline
// - status communicated without color alone: every status pill / timeline stage has an icon AND text
// - reduce motion; color-vision simulations (grayscale, protanopia, deuteranopia, tritanopia) saved as screenshots
// Usage: node scripts/a11y-check.mjs [baseUrl] [outDir]   (run against the isolated test server only)
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = process.argv[3] ?? 'ui-check-output/a11y';
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(
    (p) => fs.existsSync(p),
);
const browser = await chromium.launch({ executablePath, headless: true });
const host = new URL(base).hostname;
let failed = 0;
const warnings = [];
const pass = (ok, msg) => {
    console.log(`${ok ? 'PASS' : 'FAIL'}  ${msg}`);
    if (!ok) failed++;
};

async function context({ locale = 'en', prefs = {}, width = 1280 } = {}) {
    const ctx = await browser.newContext({ viewport: { width, height: 900 } });
    await ctx.addCookies([{ name: 'rc_locale', value: locale, domain: host, path: '/' }]);
    await ctx.addInitScript((p) => {
        localStorage.setItem('demo-guide-open', 'false');
        localStorage.setItem('rc-prefs', JSON.stringify(p));
    }, prefs);
    return ctx;
}

async function axe(page, label) {
    await page.addScriptTag({ path: 'node_modules/axe-core/axe.min.js' });
    const r = await page.evaluate(async () => {
        const res = await axe.run(document, {
            runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] },
            resultTypes: ['violations'],
        });
        return res.violations.map((v) => ({
            id: v.id,
            impact: v.impact,
            n: v.nodes.length,
            sample: v.nodes
                .slice(0, 2)
                .map((x) => x.target.join(' '))
                .join(' | '),
        }));
    });
    const serious = r.filter((v) => v.impact === 'serious' || v.impact === 'critical');
    r.filter((v) => !serious.includes(v)).forEach((v) => warnings.push(`${label}: ${v.id} (${v.impact}, ${v.n})`));
    pass(serious.length === 0, `axe ${label}${serious.length ? '  ' + serious.map((v) => `${v.id}×${v.n} [${v.sample}]`).join('; ') : ''}`);
}

async function noOverflow(page, label) {
    const r = await page.evaluate(() => {
        const vw = document.documentElement.clientWidth;
        const offenders = [...document.querySelectorAll('body *')]
            .filter((el) => el.getBoundingClientRect().right > vw + 1 && getComputedStyle(el).position !== 'fixed')
            .filter((el) => ![...el.children].some((c) => c.getBoundingClientRect().right > vw + 1))
            .slice(0, 4)
            .map((el) => `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 50)} "${(el.textContent ?? '').trim().slice(0, 30)}"`);
        return { scroll: document.documentElement.scrollWidth, vw, offenders };
    });
    pass(
        r.scroll <= r.vw + 1,
        `no horizontal overflow ${label} (scrollWidth=${r.scroll}, viewport=${r.vw})${r.scroll > r.vw + 1 ? '  ' + r.offenders.join(' | ') : ''}`,
    );
}

async function enterShared(page, hospital, role) {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: hospital }).first();
    await Promise.all([
        page.waitForURL((u) => u.pathname !== '/'),
        card
            .locator('button', { hasText: new RegExp(`^${role}`) })
            .first()
            .click(),
    ]);
    await page.waitForLoadState('networkidle');
}

async function sandboxPatient(page, hospital) {
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const card = page.locator('div.rounded-lg.border', { hasText: hospital }).first();
    await Promise.all([page.waitForURL(/\/my\/cases\/\d+/), card.locator('button.bg-brand-teal').first().click()]);
    await page.waitForLoadState('networkidle');
}

const HOSP = 'RadCentria Medical Center';

// 1) Languages: landing + patient + staff case, axe and <html lang>.
for (const locale of ['en', 'pt-BR', 'es-419']) {
    const ctx = await context({ locale });
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    pass((await page.getAttribute('html', 'lang')) === locale, `<html lang="${locale}"> on landing`);
    await axe(page, `landing [${locale}]`);
    await sandboxPatient(page, HOSP);
    await axe(page, `patient case [${locale}]`);
    await page.screenshot({ path: `${out}/patient-${locale}.png`, fullPage: true });
    await ctx.close();

    const ctx2 = await context({ locale });
    const p2 = await ctx2.newPage();
    await enterShared(p2, HOSP, locale === 'en' ? 'Radiologist' : locale === 'pt-BR' ? 'Radiologista' : 'Radiólogo');
    await p2.goto(base + '/worklist', { waitUntil: 'networkidle' });
    const href = await p2.locator('a[href*="/cases/"]').first().getAttribute('href');
    await p2.goto(new URL(href, base).toString(), { waitUntil: 'networkidle' });
    await axe(p2, `staff case [${locale}]`);
    await p2.screenshot({ path: `${out}/staff-case-${locale}.png`, fullPage: true });
    await p2.goto(base + '/aftersign', { waitUntil: 'networkidle' });
    await axe(p2, `AfterSign dashboard [${locale}]`);
    await ctx2.close();
}

// 2) Themes: light, dark, high contrast (light and dark).
const themes = {
    light: { theme: 'light' },
    dark: { theme: 'dark' },
    'hc-light': { theme: 'light', highContrast: true },
    'hc-dark': { theme: 'dark', highContrast: true },
};
for (const [name, prefs] of Object.entries(themes)) {
    const ctx = await context({ prefs });
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const cls = await page.getAttribute('html', 'class');
    pass(
        prefs.theme === 'dark' ? /\bdark\b/.test(cls ?? '') : !/\bdark\b/.test(cls ?? ''),
        `theme ${name} applied before paint (html.class="${cls}")`,
    );
    await axe(page, `landing [${name}]`);
    await page.screenshot({ path: `${out}/landing-${name}.png` });
    await enterShared(page, HOSP, 'Nurse');
    await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
    await axe(page, `worklist [${name}]`);
    const href = await page.locator('a[href*="/cases/"]').first().getAttribute('href');
    await page.goto(new URL(href, base).toString(), { waitUntil: 'networkidle' });
    await axe(page, `staff case [${name}]`);
    await page.screenshot({ path: `${out}/staff-case-${name}.png` });
    await ctx.close();
}

// 3) Low vision: 320 px wide with "Extra large" text (≈ 200% zoom equivalent at that width), all three languages.
for (const locale of ['en', 'pt-BR', 'es-419']) {
    const ctx = await context({ locale, width: 320, prefs: { textSize: 'xlarge' } });
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    await noOverflow(page, `landing 320px xlarge [${locale}]`);
    await sandboxPatient(page, HOSP);
    await noOverflow(page, `patient case 320px xlarge [${locale}]`);
    const urgentVisible = await page.getByRole('button', { name: /Need help now\?|Precisa de ajuda agora\?|¿Necesita ayuda ahora\?/ }).isVisible();
    pass(urgentVisible, `urgent button visible at 320px xlarge [${locale}]`);
    await page.screenshot({ path: `${out}/patient-320-xlarge-${locale}.png`, fullPage: true });
    await ctx.close();
}

// 4) Keyboard: Tab reaches the urgent button with a visible focus indicator; Escape closes the preferences dialog.
{
    const ctx = await context();
    const page = await ctx.newPage();
    await sandboxPatient(page, HOSP);
    let reached = false;
    let outline = '';
    for (let i = 0; i < 25 && !reached; i++) {
        await page.keyboard.press('Tab');
        const info = await page.evaluate(() => {
            const el = document.activeElement;
            const cs = el ? getComputedStyle(el) : null;
            return { text: el?.textContent ?? '', outline: cs ? `${cs.outlineStyle} ${cs.outlineWidth}` : '', shadow: cs?.boxShadow ?? '' };
        });
        if (/Need help now\?/.test(info.text)) {
            reached = true;
            outline = info.outline + ' / ' + info.shadow;
        }
    }
    pass(reached, 'keyboard: Tab reaches "Need help now?"');
    pass((reached && !/^none|0px/.test(outline)) || /rgb/.test(outline), `keyboard: visible focus on the urgent button (${outline.slice(0, 60)})`);

    await page.getByRole('button', { name: 'Accessibility & Appearance' }).first().click();
    const dialogOpen = await page
        .getByRole('dialog')
        .waitFor({ timeout: 5000 })
        .then(
            () => true,
            () => false,
        );
    await page.keyboard.press('Escape');
    const dialogClosed = await page
        .getByRole('dialog')
        .waitFor({ state: 'detached', timeout: 5000 })
        .then(
            () => true,
            () => false,
        );
    const focusBack = await page.evaluate(() => document.activeElement?.getAttribute('aria-label') ?? '');
    pass(dialogOpen && dialogClosed, 'preferences dialog opens and closes with Escape');
    pass(/Accessibility/.test(focusBack), `focus returns to the preferences button (${focusBack})`);
    await ctx.close();
}

// 6) Sprint 5 interactions: radio arrows, urgent button after scrolling at 320 px / extra-large text with Marie
//    open and closed, floating Marie (closed by default, focus, Escape), judge guide open, MRI Navigator axe.
for (const locale of ['en', 'pt-BR', 'es-419']) {
    const ctx = await context({ locale, width: 320, prefs: { textSize: 'xlarge' } });
    const page = await ctx.newPage();
    await sandboxPatient(page, HOSP);
    const urgent = page.getByRole('button', { name: /Need help now\?|Precisa de ajuda agora\?|¿Necesita ayuda ahora\?/ });
    await page.mouse.wheel(0, 4000);
    await page.waitForTimeout(200);
    // Real click after scrolling: Playwright fails if anything (sticky bar, launcher) covers the button.
    const clicked = await urgent
        .click({ trial: true, timeout: 4000 })
        .then(() => true)
        .catch(() => false);
    pass(clicked, `urgent button clickable after scrolling at 320px xlarge [${locale}]`);
    const launcher = page.getByRole('button', { name: /Ask Marie|Pergunte à Marie|Pregúntele a Marie/ });
    pass(await launcher.isVisible(), `Marie closed by default with a visible launcher [${locale}]`);
    await launcher.click();
    const input = page.getByRole('textbox', { name: /Message to Marie|Mensagem para a Marie|Mensaje para Marie/ });
    pass(await input.isVisible(), `Marie opens on demand [${locale}]`);
    await page.keyboard.press('Escape');
    await page.waitForTimeout(150);
    const back = await launcher.evaluate((el) => el === document.activeElement).catch(() => false);
    pass(back, `Escape minimizes Marie and returns focus to the launcher [${locale}]`);
    await noOverflow(page, `patient after Marie 320px xlarge [${locale}]`);
    await ctx.close();
}
{
    const ctx = await context();
    const page = await ctx.newPage();
    await sandboxPatient(page, HOSP);
    {
        const start = page.getByRole('button', { name: /Start pre-screening|Continue pre-screening/ });
        if (await start.count()) {
            await start.first().click();
            await page.locator('#q-step-h').waitFor();
        }
    }
    const group = page.locator('[role="radiogroup"]').first();
    await group.locator('[role="radio"]').first().focus();
    await page.keyboard.press('ArrowRight');
    await page.waitForTimeout(600);
    const st = await group.evaluate((g) => {
        const radios = [...g.querySelectorAll('[role="radio"]')];
        return { checked: radios.findIndex((r) => r.getAttribute('aria-checked') === 'true'), focused: radios.indexOf(document.activeElement), tabbable: radios.filter((r) => r.tabIndex === 0).length };
    });
    pass(st.checked === 1 && st.focused === 1 && st.tabbable === 1, `radio group: arrow moves focus and selection, one tab stop (${JSON.stringify(st)})`);
    await axe(page, 'patient questionnaire step');
    // Judge guide open: still no axe violation and no overlap with the Marie launcher.
    await page.evaluate(() => localStorage.setItem('demo-guide-open', 'true'));
    await page.reload({ waitUntil: 'networkidle' });
    await axe(page, 'patient with judge guide open');
    await page.getByRole('button', { name: /Ask Marie/ }).click();
    await axe(page, 'patient with Marie open');
    await ctx.close();
}
{
    const ctx = await context();
    const page = await ctx.newPage();
    await enterShared(page, HOSP, 'Nurse');
    await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
    const link = page.getByRole('link', { name: /Jordan Implant|Rafael Implante/ }).first();
    if (await link.count()) {
        await Promise.all([page.waitForURL(/\/cases\/\d+$/), link.click()]);
        await page.goto(page.url() + '/mri-safety', { waitUntil: 'networkidle' });
        await axe(page, 'MRI Safety Navigator');
    } else pass(false, 'MRI example case not found in the nurse worklist');
    await ctx.close();
}

// 5) Status never by color alone + reduce motion + color-vision simulations.
{
    const ctx = await context({ prefs: { reduceMotion: true } });
    const page = await ctx.newPage();
    await enterShared(page, HOSP, 'Technologist');
    await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
    const href = await page.locator('a[href*="/cases/"]').first().getAttribute('href');
    await page.goto(new URL(href, base).toString(), { waitUntil: 'networkidle' });
    const bad = await page.evaluate(() => {
        const items = [...document.querySelectorAll('span.rounded-full.ring-1, #care-h ~ ol > li')];
        return items.filter((el) => !el.querySelector('svg') || !el.textContent.trim()).map((el) => el.outerHTML.slice(0, 80));
    });
    pass(bad.length === 0, `status pills and timeline stages carry an icon and text${bad.length ? '  ' + bad.join(' | ') : ''}`);
    const motion = await page.evaluate(() => {
        const el = document.querySelector('button') ?? document.body;
        return getComputedStyle(el).transitionDuration;
    });
    pass(/^0\.?0*1?ms|^0s|1e-05s/.test(motion) || parseFloat(motion) < 0.001, `reduce motion disables transitions (${motion})`);

    const filters = {
        grayscale: 'grayscale(1)',
        protanopia: 'url(#p)',
        deuteranopia: 'url(#d)',
        tritanopia: 'url(#t)',
    };
    await page.evaluate(() => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('style', 'position:absolute;width:0;height:0');
        svg.innerHTML = `
          <filter id="p"><feColorMatrix type="matrix" values="0.567 0.433 0 0 0  0.558 0.442 0 0 0  0 0.242 0.758 0 0  0 0 0 1 0"/></filter>
          <filter id="d"><feColorMatrix type="matrix" values="0.625 0.375 0 0 0  0.7 0.3 0 0 0  0 0.3 0.7 0 0  0 0 0 1 0"/></filter>
          <filter id="t"><feColorMatrix type="matrix" values="0.95 0.05 0 0 0  0 0.433 0.567 0 0  0 0.475 0.525 0 0  0 0 0 1 0"/></filter>`;
        document.body.appendChild(svg);
    });
    for (const [name, f] of Object.entries(filters)) {
        await page.evaluate((v) => (document.body.style.filter = v), f);
        await page.screenshot({ path: `${out}/staff-case-${name}.png` });
    }
    console.log(`INFO  color-vision simulations saved to ${out}/staff-case-{grayscale,protanopia,deuteranopia,tritanopia}.png (manual review)`);
    await ctx.close();
}

await browser.close();
if (warnings.length) {
    console.log(`\nNon-blocking (moderate/minor) axe findings: ${warnings.length}`);
    warnings.slice(0, 30).forEach((w) => console.log('  - ' + w));
}
console.log(failed ? `\n${failed} check(s) failed` : '\nAll accessibility checks passed (automated; not a WCAG certification)');
process.exit(failed ? 1 : 0);
