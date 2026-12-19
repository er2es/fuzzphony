// One axe sweep over EVERY page of the demo (pages.mjs: all menu pages, Under the hood, Linkage, the styleguide, the error states, the open shortcuts dialog and
// the open menu), in both interface languages and both colour schemes, WCAG 2.0/2.1 A + AA. Exits 1 on any violation. Writes $OUT/axe.json (default /out).
//
//   docker run --rm -v "$PWD/demo/tools:/work" -v "$PWD/build/quality:/out" -e BASE=http://host.docker.internal:8015 \
//       mcr.microsoft.com/playwright:v1.55.0-noble sh -c "cd /work && npm i --no-save --no-audit --no-fund playwright@1.55.0 @axe-core/playwright >/dev/null 2>&1 && node axe.mjs"
//
// Env: BASE, OUT, WIDTHS (default 1280; "1280,375" adds a phone), LANGS (en,hu), ONLY (page names, comma separated).
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, writeFileSync } from 'node:fs';
import { pages, visit } from './pages.mjs';

const BASE = process.env.BASE ?? 'http://host.docker.internal:8099';
const OUT = process.env.OUT ?? '/out';
const widths = (process.env.WIDTHS ?? '1280').split(',').map(Number);
const langs = (process.env.LANGS ?? 'en,hu').split(',');
const ONLY = process.env.ONLY ? process.env.ONLY.split(',') : null;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const report = { checked: 0, violations: [] };
for (const page of pages) {
    if (ONLY && !ONLY.includes(page.name)) continue;
    for (const hl of langs) for (const width of widths) for (const scheme of ['light', 'dark']) {
        const context = await browser.newContext({ viewport: { width, height: 800 }, colorScheme: scheme, reducedMotion: 'reduce', locale: 'en-US' });
        const p = await context.newPage();
        const status = await visit(p, BASE, page, hl);
        const label = `${page.name} ${hl} ${width} ${scheme}`;
        if (status !== (page.status ?? 200)) {
            report.violations.push({ page: label, id: 'status', detail: `status ${status}, expected ${page.status ?? 200}` });
            console.log(`! ${label}: status ${status}`);
        }
        const result = await new AxeBuilder({ page: p }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
        report.checked++;
        for (const v of result.violations) {
            console.log(`! axe ${label}: ${v.id} (${v.impact}) x${v.nodes.length}: ${v.help}`);
            for (const n of v.nodes.slice(0, 3)) console.log(`    ${n.target.join(' ')}  ${n.html.slice(0, 120)}`);
            report.violations.push({ page: label, id: v.id, impact: v.impact, nodes: v.nodes.slice(0, 5).map((n) => n.target.join(' ')) });
        }
        await context.close();
    }
}
await browser.close();
writeFileSync(`${OUT}/axe.json`, JSON.stringify(report, null, 1));
console.log(`${report.checked} page states checked, ${report.violations.length} violation(s)`);
process.exit(report.violations.length === 0 && report.checked > 0 ? 0 : 1);
