// Rendered-page language scan (Sprint 5): opens the main pages in pt-BR and es-419 against an ISOLATED server and
// lists visible text and accessible names (aria-label, title, placeholder, alt) that still look English.
// Content explicitly marked lang="en" (bibliographic titles, original-language sources) and data typed by people
// (synthetic names, free text) are skipped. Exit code 1 when anything is flagged.
// Usage: node scripts/i18n-scan.mjs [base-url]
import fs from 'node:fs';
import { chromium } from 'playwright-core';

const base = process.argv[2] ?? 'http://127.0.0.1:8765';
const executablePath = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find((p) => fs.existsSync(p));
const browser = await chromium.launch({ executablePath, headless: true });
// Words that do not occur in Portuguese or Spanish UI text.
const EN = /\b(the|and|your|with|this|that|from|open|patient|review|required|of|for|is|are|by|yes|please|show|hide|close|sign|only|step|save|back|next|answer|questions?|exam|report|follow-up|worklist|guide|settings|unknown|draft|pending|approved)\b/i;
// Proper nouns / product names / codes allowed in any language.
const ALLOW = /RadCentria|Marie|AfterSign|MRI Safety Navigator|SIIM|FHIR|RSNA|USP|GitHub|DRAFT\)|\(DRAFT|CT-|MR-|RC-|mri\.|allergy\.|renal\.|required\.|facts\.|gbca\.|safety\.|pregnancy\.|medication\.|scope\.|Sandbox Patient|Joana|Lucas|Beatriz|Rafael|Riley|Alex|Casey|Jordan|Synthetic Neuro|SN-200|Open source code/g;

const pages = [
    { role: null, path: '/' },
    { role: 'Patient', path: null },
    { role: 'Nurse', path: '/worklist' },
    { role: 'Nurse', path: 'case:Lucas Teste|Riley Example' },
    { role: 'Technologist', path: '/protocols' },
    { role: 'Radiologist', path: '/worklist' },
    { role: 'Radiologist', path: 'case:Beatriz Amostra|Alex Placeholder' },
    { role: 'Radiologist', path: '/aftersign' },
    { role: 'Radiologist', path: '/evidence' },
    { role: 'Nurse', path: 'mri:Rafael Implante|Jordan Implant' },
    { role: null, path: '/about' },
];

const flagged = [];
for (const locale of ['pt-BR', 'es-419']) {
    for (const hospital of ['Brazilian Medical Center', 'US Medical Center']) {
        const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
        await ctx.addInitScript(() => localStorage.setItem('demo-guide-open', 'false'));
        await ctx.addCookies([{ name: 'rc_locale', value: locale, url: base }]);
        const page = await ctx.newPage();
        for (const p of pages) {
            if (p.role === null && hospital !== 'Brazilian Medical Center') continue;
            await page.goto(base + '/', { waitUntil: 'networkidle' });
            if (p.role) {
                const card = page.locator('div.rounded-lg.border', { hasText: hospital });
                const btn = card.locator('button', { hasText: new RegExp(p.role === 'Patient' ? 'Paciente' : p.role === 'Nurse' ? 'Enferm' : p.role === 'Technologist' ? 'Técnic|Tecnólog' : 'Radiólog|Radiolog') }).first();
                await Promise.all([page.waitForURL((u) => u.pathname !== '/'), btn.click()]);
                await page.waitForLoadState('networkidle');
            }
            if (p.path?.startsWith('case:') || p.path?.startsWith('mri:')) {
                await page.goto(base + '/worklist', { waitUntil: 'networkidle' });
                const link = page.getByRole('link', { name: new RegExp(p.path.split(':')[1]) }).first();
                if (!(await link.count())) continue;
                await Promise.all([page.waitForURL(/\/cases\/\d+$/), link.click()]);
                if (p.path.startsWith('mri:')) await page.goto(page.url() + '/mri-safety', { waitUntil: 'networkidle' });
            } else if (p.path) {
                const r = await page.goto(base + p.path, { waitUntil: 'networkidle' });
                if (!r || r.status() >= 400) continue;
            }
            await page.waitForLoadState('networkidle');
            const texts = await page.evaluate(() => {
                const out = [];
                const skip = (el) => el.closest('[lang="en"], script, style, code, pre, svg, textarea, [data-i18n-skip]');
                const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
                while (walker.nextNode()) {
                    const n = walker.currentNode;
                    const s = n.textContent.trim();
                    if (s.length > 2 && n.parentElement && !skip(n.parentElement) && n.parentElement.offsetParent !== null) out.push(s);
                }
                document.querySelectorAll('[aria-label],[title],[placeholder],img[alt]').forEach((el) => {
                    if (skip(el)) return;
                    for (const a of ['aria-label', 'title', 'placeholder', 'alt']) if (el.getAttribute(a)) out.push(`[${a}] ${el.getAttribute(a)}`);
                });
                return [...new Set(out)];
            });
            for (const s of texts) {
                const cleaned = s.replace(ALLOW, ' ');
                if (EN.test(cleaned)) flagged.push(`${locale} · ${hospital} · ${p.role ?? '-'} ${p.path ?? ''} :: ${s.slice(0, 140)}`);
            }
        }
        await ctx.close();
    }
}
await browser.close();
const unique = [...new Set(flagged)];
fs.mkdirSync('ui-check-output', { recursive: true });
fs.writeFileSync('ui-check-output/i18n-scan.txt', unique.join('\n'));
console.log(unique.slice(0, 120).join('\n'));
console.log(`\n${unique.length} flagged string(s) (full list: ui-check-output/i18n-scan.txt)`);
process.exitCode = unique.length ? 1 : 0;
