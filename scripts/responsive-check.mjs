// Responsive + accessibility smoke: horizontal overflow at small widths, guide closes on Escape.
// Usage: node scripts/responsive-check.mjs [baseUrl] [outDir]
import { chromium } from 'playwright-core';
import fs from 'node:fs';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const out = process.argv[3] ?? 'ui-check-output/responsive';
fs.mkdirSync(out, { recursive: true });
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath, headless: true });
let failed = 0;

for (const width of [320, 390, 768, 1280]) {
    const ctx = await browser.newContext({ viewport: { width, height: 900 } });
    await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    const r = await page.evaluate(() => {
        const vw = document.documentElement.clientWidth;
        const offenders = [...document.querySelectorAll('body *')]
            .filter((el) => el.getBoundingClientRect().right > vw + 1 && getComputedStyle(el).position !== 'fixed')
            .slice(0, 5)
            .map((el) => `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 60)}`);
        return { scroll: document.documentElement.scrollWidth, vw, offenders };
    });
    const ok = r.scroll <= r.vw;
    console.log(`${ok ? 'PASS' : 'FAIL'}  landing ${width}px  scrollWidth=${r.scroll} viewport=${r.vw}${ok ? '' : '  ' + r.offenders.join(' | ')}`);
    if (!ok) failed++;
    await page.screenshot({ path: `${out}/landing-${width}.png`, fullPage: true });
    await ctx.close();
}

// Judge guide: opens, closes with Escape, focus returns to the toggle.
{
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
    const page = await ctx.newPage();
    await page.goto(base + '/', { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: 'Judge guide' }).click();
    const opened = await page.getByRole('complementary', { name: 'Guided demo' }).isVisible();
    await page.keyboard.press('Escape');
    const closed = !(await page.getByRole('complementary', { name: 'Guided demo' }).count());
    const focusOk = await page.evaluate(() => document.activeElement?.textContent?.includes('Judge guide') ?? false);
    const ok = opened && closed && focusOk;
    console.log(`${ok ? 'PASS' : 'FAIL'}  judge guide opens, closes on Escape, focus returns (opened=${opened} closed=${closed} focus=${focusOk})`);
    if (!ok) failed++;
    await ctx.close();
}

await browser.close();
console.log(failed ? `\n${failed} check(s) failed` : '\nAll responsive/accessibility checks passed');
process.exit(failed ? 1 : 0);
