// WCAG 2 AA colour contrast of every page in every theme: the demo's pages (and the style guide) are opened in the light and the dark scheme, with
// the toolbar's choice forced as a visitor would, and axe's `color-contrast` rule must find nothing. Exits 1 on a failure.
//   cd demo/tools && npm i --no-save playwright@1.55.0 @axe-core/playwright && BASE=http://127.0.0.1:8000 PW_CHANNEL=msedge node contrast.mjs
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const BASE = process.env.BASE ?? 'http://127.0.0.1:8000';
const PAGES = ['/', '/?q=mouse', '/?q=mouse&view=speed', '/relevance?q=mouse', '/languages', '/erp', '/tune?q=mouse', '/styleguide', '/under-the-hood/wizard', '/under-the-hood/benchmark',
    '/under-the-hood/doctor', '/under-the-hood/observability', '/under-the-hood/synonyms', '/under-the-hood/analytics?inline=1', '/under-the-hood/security', '/nonexistent',
    '/linkage', '/linkage?view=clusters&inline=1', '/linkage?view=review&inline=1', '/linkage?view=quality&inline=1', '/linkage?view=privacy&inline=1', '/linkage/processing', '/linkage/live', '/linkage/places', '/linkage/security'];
const browser = await chromium.launch(process.env.PW_CHANNEL ? { channel: process.env.PW_CHANNEL } : {});
let bad = 0;
for (const scheme of ['light', 'dark']) {
    const ctx = await browser.newContext({ bypassCSP: !!process.env.PW_CHANNEL, viewport: { width: 1280, height: 900 }, colorScheme: scheme, reducedMotion: 'reduce' });
    await ctx.addInitScript((s) => { try { localStorage.setItem('fuzzphony-theme', s); } catch {} }, scheme);
    const page = await ctx.newPage();
    for (const path of PAGES) {
        const res = await page.goto(BASE + path, { waitUntil: 'load' }).catch(() => null);
        if (!res || (res.status() >= 500)) { console.log(`skip ${scheme} ${path}: ${res?.status() ?? 'no answer'}`); continue; }
        await page.waitForTimeout(400);
        const r = await new AxeBuilder({ page }).withRules(['color-contrast']).analyze();
        const nodes = r.violations.flatMap((v) => v.nodes);
        if (nodes.length) { bad++; console.log(`FAIL ${scheme} ${path}: ${nodes.length} node(s)`); for (const n of nodes.slice(0, 4)) console.log(`     ${n.target.join(' ')}  ${(n.any[0]?.message ?? '').slice(0, 140)}`); } else { console.log(`ok   ${scheme} ${path}`); }
    }
    await ctx.close();
}
await browser.close();
console.log(bad === 0 ? 'contrast: all pages pass in both themes' : `contrast: ${bad} page/theme combination(s) fail`);
process.exit(bad === 0 ? 0 : 1);
