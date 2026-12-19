// Visual regression: screenshots of the main pages (light and dark, 1280 and 375 px; en and hu on three pages) against the PNGs committed in baseline/.
// Dynamic parts (timings, counts, request ids, charts of live numbers) are masked before the shot. A pixel differs when pixelmatch's colour distance is above
// THRESHOLD; the page fails when more than MAX_DIFF of its pixels differ. Fonts and anti-aliasing differ between machines, so baselines are made ONLY in the
// official Playwright image (stable fonts); run the comparison there too:
//
//   compare:  docker run --rm -v "$PWD/demo/tools:/work" -v "$PWD/build/quality:/out" -e BASE=http://host.docker.internal:8015 \
//               mcr.microsoft.com/playwright:v1.55.0-noble sh -c "cd /work && npm i --no-save --no-audit --no-fund playwright@1.55.0 pixelmatch@5.3.0 pngjs@7.0.0 >/dev/null 2>&1 && node visual.mjs"
//   update:   the same with `node visual.mjs --update` (rewrites demo/tools/baseline/*.png; commit them)
//
// A failing page leaves <OUT>/visual/<name>.actual.png and <name>.diff.png. Env: BASE, OUT, THRESHOLD (0.15), MAX_DIFF (0.002 = 0.2 % of the pixels), ONLY.
import { chromium } from 'playwright';
import pixelmatch from 'pixelmatch';
import { PNG } from 'pngjs';
import { existsSync, mkdirSync, readFileSync, writeFileSync, readdirSync } from 'node:fs';
import { pages, visit } from './pages.mjs';

const BASE = process.env.BASE ?? 'http://host.docker.internal:8099';
const OUT = (process.env.OUT ?? '/out') + '/visual';
const DIR = new URL('./baseline/', import.meta.url).pathname;
const THRESHOLD = Number(process.env.THRESHOLD ?? 0.15);
const MAX_DIFF = Number(process.env.MAX_DIFF ?? 0.002);
const update = process.argv.includes('--update');
const ONLY = process.env.ONLY ? process.env.ONLY.split(',') : null;
mkdirSync(OUT, { recursive: true });
mkdirSync(DIR, { recursive: true });

// the pages that matter, by name (pages.mjs): hu is shot for the first three only
const picks = ['home-query', 'relevance', 'erp', 'tune', 'doctor', 'synonyms', 'security-limited', 'styleguide', 'error-404', 'shortcuts'];
const huPages = ['home-query', 'erp', 'shortcuts'];
// parts that change between runs: the timings, counts, ids, the "x ms" / "x rows" readouts, toasts, the analytics and observability numbers
const MASK = ['[data-volatile]', '.timing', '.bar', '.bars', '.count', '.stat-value', 'time', 'code.request-id', '#toasts', '[data-controller~="live"]', '.metric', '.spark', 'turbo-frame[loading=lazy]', '.sync-status', '.speed', '.speed-bars', '.hero-stats', '.facet-count', '.hits-count'];
const css = `${MASK.join(',')} { visibility: hidden !important; } *, *::before, *::after { animation: none !important; transition: none !important; caret-color: transparent !important; }`;

const browser = await chromium.launch();
let failures = 0, wrote = 0, checked = 0;
for (const page of pages.filter((x) => picks.includes(x.name))) {
    if (ONLY && !ONLY.includes(page.name)) continue;
    for (const hl of huPages.includes(page.name) ? ['en', 'hu'] : ['en']) for (const width of [1280, 375]) for (const scheme of ['light', 'dark']) {
        const name = `${page.name}-${hl}-${width}-${scheme}`;
        const context = await browser.newContext({ viewport: { width, height: 800 }, colorScheme: scheme, reducedMotion: 'reduce', locale: 'en-US', deviceScaleFactor: 1 });
        const p = await context.newPage();
        await visit(p, BASE, page, hl);
        await p.addStyleTag({ content: css });
        const shot = await p.screenshot({ fullPage: true, type: 'png' });
        await context.close();
        const file = `${DIR}${name}.png`;
        if (update || !existsSync(file)) {
            // a full page can be very tall: keep the baseline small by cutting it at 2400 px
            writeFileSync(file, crop(shot));
            wrote++;
            if (!update) console.log(`new baseline ${name}`);
            continue;
        }
        const actual = PNG.sync.read(crop(shot)), base = PNG.sync.read(readFileSync(file));
        checked++;
        if (actual.width !== base.width || actual.height !== base.height) {
            console.log(`! ${name}: size ${actual.width}x${actual.height}, baseline ${base.width}x${base.height}`);
            writeFileSync(`${OUT}/${name}.actual.png`, PNG.sync.write(actual));
            failures++;
            continue;
        }
        const diff = new PNG({ width: base.width, height: base.height });
        const n = pixelmatch(base.data, actual.data, diff.data, base.width, base.height, { threshold: THRESHOLD });
        const ratio = n / (base.width * base.height);
        if (ratio > MAX_DIFF) {
            console.log(`! ${name}: ${(ratio * 100).toFixed(2)} % of the pixels differ (limit ${(MAX_DIFF * 100).toFixed(2)} %)`);
            writeFileSync(`${OUT}/${name}.actual.png`, PNG.sync.write(actual));
            writeFileSync(`${OUT}/${name}.diff.png`, PNG.sync.write(diff));
            failures++;
        }
    }
}
await browser.close();
const size = readdirSync(DIR).reduce((s, f) => s + readFileSync(DIR + f).length, 0);
console.log(update ? `${wrote} baselines written, ${(size / 1048576).toFixed(2)} MB` : `${checked} compared, ${wrote} new, ${failures} failed; baselines ${(size / 1048576).toFixed(2)} MB`);
process.exit(failures === 0 ? 0 : 1);

function crop(buffer) {
    const png = PNG.sync.read(buffer);
    if (png.height <= 2400) return buffer;
    const out = new PNG({ width: png.width, height: 2400 });
    PNG.bitblt(png, out, 0, 0, png.width, 2400, 0, 0);
    return PNG.sync.write(out, { colorType: 2, deflateLevel: 9 }); // no alpha: smaller
}
