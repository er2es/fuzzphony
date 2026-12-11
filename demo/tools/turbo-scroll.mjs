// Same-page visits through Turbo: no full document reload (a window marker survives) and the reader stays where they are (scrollY and the
// viewport position of the page title before and after). BASE=http://localhost:8005 PW_CHANNEL=msedge node turbo-scroll.mjs
import { chromium } from 'playwright';
const B = process.env.BASE ?? 'http://localhost:8005';
const b = await chromium.launch(process.env.PW_CHANNEL ? { channel: process.env.PW_CHANNEL } : {});
const ctx = await b.newContext({ viewport: { width: 1280, height: 600 } });
const p = await ctx.newPage();
p.setDefaultTimeout(15000);
let bad = 0;
const state = () => p.evaluate(() => ({ y: Math.round(scrollY), anchor: Math.round(document.querySelector('main h1').getBoundingClientRect().top), marker: window.__m === 1, max: document.documentElement.scrollHeight - innerHeight, url: location.pathname + location.search }));

const scenarios = [
    ['Places filter (locale chip)', '/linkage/places', () => p.locator('main a.chip', { hasText: 'English' }).first()],
    ['Places pagination (Next)', '/linkage/places', () => p.locator('main a.chip', { hasText: /^Next/ }).first()],
    ['Places example chip (a/b)', '/linkage/places', () => p.locator('main a.chip', { hasText: 'Pozsony' }).first()],
    ['Linkage tab (Company)', '/linkage?view=clusters', () => p.locator('main a', { hasText: /^Company$/ }).first()],
    ['Search example chip', '/', () => p.locator('main a.chip', { hasText: 'creme' }).first()],
    ['ERP tab (Companies)', '/erp', () => p.locator('main a.chip', { hasText: 'Companies' }).first()],
    ['ERP example chip', '/erp', () => p.locator('main a.chip', { hasText: 'kovacz nora' }).first()],
    ['Languages switcher (Deutsch)', '/languages', () => p.locator('main a.chip', { hasText: 'Deutsch' }).first()],
    ['Languages example chip', '/languages', () => p.locator('main a', { hasText: 'creme brulee' }).first()],
    ['Synonyms index chip (German)', '/under-the-hood/synonyms', () => p.locator('main a.chip', { hasText: 'German' }).first()],
    ['Synonyms try-a-word chip', '/under-the-hood/synonyms', () => p.locator('main a.chip', { hasText: 'headset' }).first()],
    ['Synonyms save (POST)', '/under-the-hood/synonyms', () => p.locator('main form[method=post] button[type=submit]').first()],
    ['Live changes example chip', '/linkage/live', () => p.locator('main a.chip', { hasText: '#7' }).first()],
    ['Live changes save (POST)', '/linkage/live?row=7', () => p.locator('main form[method=post] button[type=submit]').first()],
    ['ERP sync (POST)', '/erp?tab=sync', () => p.locator('main form[method=post] button:not([disabled])').first()],
];
for (const [name, url, act] of scenarios) {
    await p.goto(B + url, { waitUntil: 'load' });
    await p.evaluate(() => {
        window.__m = 1;
    });
    const max = await p.evaluate(() => document.documentElement.scrollHeight - innerHeight);
    const want = Math.min(250, Math.max(0, max));
    await p.evaluate((y) => scrollTo(0, y), want);
    await p.waitForTimeout(150);
    if (/pagination|save|sync/i.test(name)) await act().evaluate((el) => el.scrollIntoView({ block: 'center' }));
    await p.waitForTimeout(150);
    const before = await state();
    let after;
    try {
        await act().evaluate((el) => el.click());
        await p.waitForFunction(() => !document.documentElement.hasAttribute('data-navigating') && !document.documentElement.hasAttribute('data-busy'), null, { timeout: 8000 }).catch(() => {});
        await p.waitForTimeout(900);
        after = await state();
    } catch (e) {
        console.log(`FAIL ${name}: ${String(e).split('\n')[0]}`);
        bad++;
        continue;
    }
    const ok = after.marker && (after.y === Math.min(before.y, after.max) || Math.abs(after.y - before.y - (after.max - before.max)) <= 2) && (after.anchor === before.anchor || after.y === after.max || Math.abs(after.y - before.y - (after.max - before.max)) <= 2) && (before.y > 0 || before.max <= 0);
    if (!ok) bad++;
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}: scrollY ${before.y}->${after.y} (max ${before.max}->${after.max}), title top ${before.anchor}->${after.anchor}, no reload ${after.marker}, ${before.url} -> ${after.url}`);
}
await b.close();
process.exit(bad ? 1 : 0);
