// Behaviour of the interface that screenshots cannot show: the results appear in place while typing, the field's clear button and
// the "/" shortcut, the suggestion panel with the keyboard, a facet, the Speed view. Run like shots.mjs (see there); exits 1 on a failure.
//
// Needs Playwright 1.55.0 (the version of the official image mcr.microsoft.com/playwright:v1.55.0-noble; shots.mjs has the docker command, with `node flows.mjs`).
// With a locally installed browser: `cd demo/tools && npm i --no-save playwright@1.55.0 @axe-core/playwright`, then
//   BASE=http://localhost:8000 PW_CHANNEL=msedge node flows.mjs
// Checks that depend on the catalogue size read it from the page, so they hold on a 20 000-row stack as on the 500 000-row default.
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const BASE = process.env.BASE ?? 'http://host.docker.internal:8099';
const browser = await chromium.launch(process.env.PW_CHANNEL ? { channel: process.env.PW_CHANNEL } : {});
// a locally installed browser (PW_CHANNEL=msedge) needs the page's CSP out of the way for the injected axe script
const bypassCSP = !!process.env.PW_CHANNEL;
const results = [];
const check = (name, ok, detail = '') => {
    results.push(ok);
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${ok ? '' : ': ' + detail}`);
};

// php -S serves one connection at a time and Chromium opens speculative sockets, which can stall a load for a while: retry once.
const go = async (page, url) => {
    try {
        await page.goto(url, { waitUntil: 'load', timeout: 10000 });
    } catch {
        await page.goto(url, { waitUntil: 'load', timeout: 20000 });
    }
};


// ---- the Linkage page: chips fill the form from real rows, results with explanation, the address holds the state, the other tabs, a phone
{
    const ctx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
    const lk = await ctx.newPage();
    lk.setDefaultTimeout(15000);
    const errors = [];
    lk.on('pageerror', (e) => errors.push(e.message));
    await go(lk, BASE + '/linkage');
    check('linkage: the menu has the item and marks it as the current page', (await lk.locator('.nav a[aria-current=page]').innerText()).trim() === 'Linkage');
    const chipCount = await lk.locator('.lk-examples .chip').count();
    check('linkage: example chips in both languages are offered (person)', chipCount >= 10 && (await lk.locator('.lk-examples .chip').filter({ hasText: 'no match' }).count()) === 2, String(chipCount));
    check('linkage: nothing is searched before a record is given (a hint, no list)', (await lk.locator('.lk-cand').count()) === 0 && (await lk.locator('.lk-hint').count()) === 1);

    // every kind of person chip: results, the source row, the bars, the verdict badges, k of n
    for (const label of ['typo', 'married name', 'nickname', 'day / month swapped']) {
        await go(lk, BASE + '/linkage');
        await lk.locator('.lk-examples .chip').filter({ hasText: label }).first().click();
        await lk.waitForSelector('.lk-cand');
        const n = await lk.locator('.lk-cand').count();
        check(`linkage: the chip "${label}" lists candidates with bars per field`, n > 0 && (await lk.locator('.lk-cand').first().locator('.lk-fields-explained li').count()) >= 4, String(n));
        check(`linkage: the chip "${label}" shows the source row, verdict badges and "true duplicates found k of n"`, (await lk.locator('.badge.source').count()) === 1 && (await lk.locator('.badge[class*=verdict-]').count()) === n && /True duplicates found: \d+ of \d+/.test(await lk.locator('.lk-truth').innerText()));
    }
    await go(lk, BASE + '/linkage');
    await lk.locator('.lk-examples .chip').filter({ hasText: 'typo' }).first().click();
    await lk.waitForSelector('.lk-cand');
    const url = new URL(lk.url());
    check('linkage: the address holds the chip and the filled fields only (no default value)', url.searchParams.get('c') === 'hu-typo' && url.searchParams.has('name') && !url.searchParams.has('p') && !url.searchParams.has('view'), lk.url());
    const caption = await lk.locator('.summary .stat-caption').innerText();
    check('linkage: the timing is shown, blocking SQL and scoring, with the candidates scored', /blocking SQL [\d.]+ ms · scoring [\d.]+ ms · \d+ candidates scored/.test(caption), caption);
    const bitsClasses = await lk.locator('.lk-fields-explained li').evaluateAll((els) => els.map((e) => e.className));
    check('linkage: the bars are coloured by sign (green for, red against) and a missing value is grey', bitsClasses.includes('is-pos') && bitsClasses.every((c) => ['is-pos', 'is-neg', 'is-missing'].includes(c)));
    // a typed value removes the truth (the probe is no longer the chip's)
    await lk.fill('#lk-birth_place', 'Pécs');
    await lk.waitForFunction(() => !document.querySelector('.lk-truth'));
    check('linkage: a changed probe has no ground truth any more (no badge, no k of n)', (await lk.locator('.badge.truth').count()) === 0);
    check('linkage: the typed fields are removable tokens, "Clear all" from two', (await lk.locator('.token').count()) >= 3 && (await lk.locator('.token-clear').count()) === 1);
    await lk.locator('.token').filter({ hasText: 'birth place' }).click();
    await lk.waitForFunction(() => !new URL(location.href).searchParams.has('birth_place'));
    check('linkage: a token removes its field from the form and the address', (await lk.inputValue('#lk-birth_place')) === '');
    await lk.locator('.token-clear').click();
    await lk.waitForFunction(() => document.querySelectorAll('.lk-cand').length === 0);
    check('linkage: Clear all empties the form and the address', (await lk.locator('.token').count()) === 0 && new URL(lk.url()).search === '', lk.url());
    // a stranger
    await lk.locator('.lk-examples .chip').filter({ hasText: 'no match' }).first().click();
    await lk.waitForSelector('.lk-cand, .lk-hint');
    check('linkage: the "no match" chip has no source row and no ground truth', (await lk.locator('.badge.source, .badge.truth').count()) === 0 && (await lk.locator('.lk-truth').count()) === 0 && (await lk.locator('.badge.verdict-match').count()) === 0);
    // the address reproduces the page
    await go(lk, lk.url());
    check('linkage: a shared address reproduces the page', (await lk.inputValue('#lk-name')) !== '');
    await lk.locator('.lk-examples .chip').filter({ hasText: 'typo' }).first().click();
    await lk.waitForSelector('.lk-cand');
    await lk.locator('label[for=view-sql]').click();
    check('linkage: the SQL tab shows the blocking statement and its plan', (await lk.locator('.panel-sql pre').first().isVisible()) && /SELECT/.test(await lk.locator('.panel-sql pre').first().innerText()) && (await lk.locator('.panel-sql pre').last().innerText()).length > 40 && !(await lk.locator('.panel-results').isVisible()));
    check('linkage: the tab is in the address', new URL(lk.url()).searchParams.get('view') === 'sql');
    await lk.locator('label[for=view-weights]').click();
    const rowsW = await lk.locator('.lk-weights tbody tr').count();
    check('linkage: the trained weights panel lists m, u and the weight per comparator level, with version, lambda and the training time', rowsW >= 10 && /version \d+, trained \d{4}-\d\d-\d\d .* lambda/.test(await lk.locator('.panel-weights > p').innerText()), String(rowsW));
    await lk.locator('label[for=view-clusters]').click();
    check('linkage: the Clusters tab says it comes with the dedupe run', /coming with the dedupe run/.test(await lk.locator('.panel-clusters').innerText()));

    // the company profile
    await go(lk, BASE + '/linkage?p=company');
    check('linkage: the company form has name, tax number, registration number and city', (await lk.locator('.lk-field input').count()) === 4);
    for (const label of ['typo', 'other legal form', 'tax number typo']) {
        await go(lk, BASE + '/linkage?p=company');
        const chip = lk.locator('.lk-examples .chip').filter({ hasText: label }).first();
        if ((await chip.count()) === 0) {
            continue;
        }
        await chip.click();
        await lk.waitForSelector('.lk-cand');
        check(`linkage: the company chip "${label}" lists candidates`, (await lk.locator('.lk-cand').count()) > 0);
    }
    check('linkage: no script error on the page', errors.length === 0, errors.join(' | '));
    const axe = await new AxeBuilder({ page: lk }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']).analyze();
    check('linkage: no axe violation', axe.violations.length === 0, axe.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
    await ctx.close();

    const phone = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 844 }, reducedMotion: 'reduce', hasTouch: true });
    const ph = await phone.newPage();
    ph.setDefaultTimeout(15000);
    await go(ph, BASE + '/linkage');
    await ph.locator('.lk-examples .chip').filter({ hasText: 'typo' }).first().tap();
    await ph.waitForSelector('.lk-cand');
    check('linkage: on a phone nothing scrolls sideways and the evidence stacks under the candidate', (await ph.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)) === 0 && await ph.evaluate(() => { const c = document.querySelector('.lk-cand'); return c.querySelector('.lk-fields-explained').getBoundingClientRect().top >= c.querySelector('.lk-record').getBoundingClientRect().bottom - 1; }));
    const axeP = await new AxeBuilder({ page: ph }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']).analyze();
    check('linkage: no axe violation on a phone', axeP.violations.length === 0, axeP.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
    await phone.close();
}

await browser.close();
const failed = results.filter((ok) => !ok).length;
console.log(failed === 0 ? 'all ' + results.length + ' passed' : failed + ' failed');
process.exit(failed ? 1 : 0);
