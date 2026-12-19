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
// a fixed browser language (the interface ignores Accept-Language anyway): the flows read English unless a check asks for Hungarian
const openContext = browser.newContext.bind(browser);
browser.newContext = (options = {}) => openContext({ locale: 'en-US', ...options });
// a locally installed browser (PW_CHANNEL=msedge) needs the page's CSP out of the way for the injected axe script
const bypassCSP = !!process.env.PW_CHANNEL;
const results = [];
const skip = (name, why) => console.log(`skip ${name}: ${why}`);
const check = (name, ok, detail = '') => {
    results.push(ok);
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${ok ? '' : ': ' + detail}`);
};

// Turbo Drive swaps a page without a load event: after a click or a submit, wait until the visit is over (Turbo sets aria-busy on <html> while it runs)
// and the demo's own navigation state is gone.
// the slow part of Analytics, Relevance and the register-wide Linkage views loads in a lazy Turbo Frame (src, loading=lazy): Turbo sets `complete` when it is in
const lazyDone = (pg) => pg.waitForFunction(() => ![...document.querySelectorAll('turbo-frame[loading=lazy][src]')].some((f) => !f.hasAttribute('complete')));
const idle = async (pg) => {
    await pg.waitForTimeout(200);
    await pg.waitForFunction(() => !document.documentElement.hasAttribute('aria-busy') && !document.documentElement.hasAttribute('data-navigating'));
    await pg.waitForLoadState('load');
    await lazyDone(pg);
};

// An optimistic edit (Places, Synonyms: assets/controllers/optimistic_controller.js) answers with a toast, not a page: clear the toasts, act, wait for the new one.
const acted = async (pg, act) => {
    await pg.evaluate(() => document.querySelector('#toasts')?.replaceChildren());
    await act();
    await pg.locator('#toasts .toast').first().waitFor();
    await idle(pg);
};

// php -S serves one connection at a time and Chromium opens speculative sockets, which can stall a load for a while: retry once.
const go = async (page, url) => {
    try {
        await page.goto(url, { waitUntil: 'load', timeout: 10000 });
    } catch {
        await page.goto(url, { waitUntil: 'load', timeout: 20000 });
    }
    await lazyDone(page);
};

// DEMO_LINKAGE=0 stack (LINKAGE_OFF=1): the demo has no linkage anywhere; nothing else is checked then.
if (process.env.LINKAGE_OFF) {
    const ctx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 900 } });
    const pg = await ctx.newPage();
    pg.setDefaultTimeout(15000);
    await go(pg, BASE + '/');
    check('linkage off: the menu has no Linkage dropdown and no separator before it', (await pg.locator('.menu-linkage').count()) === 0 && (await pg.locator('.nav .nav-sep').count()) === 0);
    check('linkage off: no link to a linkage page anywhere in the menu', (await pg.locator('.toolbar a[href*="/linkage"]').count()) === 0);
    for (const path of ['/linkage', '/linkage?view=clusters', '/linkage/processing', '/linkage/live', '/linkage/places', '/linkage/security']) {
        const res = await pg.goto(BASE + path);
        check(`linkage off: ${path} is a plain "linkage is off" page (200, no error, no table)`, res?.status() === 200 && /Linkage is off in this demo/.test(await pg.locator('h1').innerText()) && (await pg.locator('main table').count()) === 0, String(res?.status()));
    }
    await go(pg, BASE + '/under-the-hood/analytics');
    check('linkage off: the Analytics index filter has no Linkage chip', !(/Linkage/.test(await pg.locator('main').innerText())));
    await go(pg, BASE + '/under-the-hood/analytics?index=linkage');
    check('linkage off: ?index=linkage falls back to all (no error)', (await pg.locator('h1').count()) === 1 && !(/Linkage/.test(await pg.locator('main').innerText())));
    await go(pg, BASE + '/under-the-hood/doctor');
    check('linkage off: the Doctor page says nothing about linkage', !(/linkage/i.test(await pg.locator('main').innerText())));
    await go(pg, BASE + '/under-the-hood/observability');
    check('linkage off: the Observability page says nothing about linkage', !(/linkage/i.test(await pg.locator('main').innerText())));
    await browser.close();
    const bad = results.filter((ok) => !ok).length;
    console.log(bad === 0 ? `all ${results.length} checks passed` : `${bad} of ${results.length} checks failed`);
    process.exit(bad === 0 ? 0 : 1);
}

// The Analytics tables list the top 15 of a log that other visitors and earlier runs share, so a word searched three times can be outranked on a used stack.
// `outrank` makes a check independent of that: it searches the word again (a plain request to /?q=, which the page logs like any deliberate search) in rounds of ten
// until the given table of the Analytics page (0 = most searched, 1 = found nothing) lists it, at most 25 rounds.
const outrank = async (pg, word, table) => {
    let words = [];
    for (let round = 0; round < 25; round++) {
        await go(pg, BASE + '/under-the-hood/analytics');
        words = (await pg.locator('.table-card').nth(table).locator('td code').allTextContents()).map((t) => t.trim());
        if (words.includes(word)) {
            return words;
        }
        await Promise.all(Array.from({ length: 10 }, () => pg.request.get(`${BASE}/?q=${encodeURIComponent(word)}`)));
        await pg.waitForTimeout(400); // the log is written after the response
    }
    return words;
};

// Content-Security-Policy (1.2.2): no 'unsafe-inline', a nonce per request. This context does NOT bypass the policy, so every page is loaded under it
// and any refused script, style or style attribute (a securitypolicyviolation event, or a console "Refused to ..." line) fails the check.
{
    const csp = await browser.newContext({ viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
    const cp = await csp.newPage();
    cp.setDefaultTimeout(15000);
    const violations = [];
    cp.on('console', (m) => /Content.Security.Policy|Refused to/i.test(m.text()) && violations.push(m.text().slice(0, 200)));
    await cp.addInitScript(() => document.addEventListener('securitypolicyviolation', (e) => console.error('Refused to (CSP event): ' + e.violatedDirective + ' ' + e.blockedURI)));
    const first = await cp.goto(BASE + '/');
    const header = (await first?.headerValue('content-security-policy')) ?? '';
    const nonce = /'nonce-([^']+)'/.exec(header)?.[1] ?? '';
    check("CSP: the header has a nonce and no 'unsafe-inline'", nonce.length >= 16 && !header.includes('unsafe-inline'), header);
    const again = await cp.goto(BASE + '/');
    check('CSP: the nonce is new for every request', !!nonce && !(await again?.headerValue('content-security-policy'))?.includes(nonce));
    check('CSP: the importmap, the theme script and the entry module carry the nonce of the header', (await cp.locator('script[type=importmap]').evaluate((el) => el.nonce)) !== '' && (await cp.locator('meta[name=csp-nonce]').getAttribute('content')) !== null);
    const links = await cp.locator('.toolbar a[href^="/"]').evaluateAll((as) => [...new Set(as.map((a) => a.getAttribute('href')))]);
    const paths = [...new Set(['/', '/?q=kovacs', '/relevance', '/languages', '/erp', '/tune', '/speed', ...links])];
    for (const path of paths) {
        await cp.goto(BASE + path, { waitUntil: 'load' }).catch(() => null);
        await cp.waitForTimeout(400);
    }
    // the interactive parts: the suggestion panel, the header search, a Turbo visit, the Playground bars
    await cp.goto(BASE + '/');
    await cp.locator('input[type=search]').first().fill('kov').catch(() => null);
    await cp.waitForTimeout(600);
    await cp.keyboard.press('Control+K');
    await cp.waitForTimeout(300);
    await cp.keyboard.type('anna');
    await cp.waitForTimeout(800);
    await cp.keyboard.press('Escape');
    await cp.locator('.nav a').nth(1).click().catch(() => null);
    await cp.waitForTimeout(800);
    check(`CSP: ${paths.length} pages and the interactive parts run without a violation`, violations.length === 0, violations.slice(0, 3).join(' | '));
    const bar = await cp.goto(BASE + '/?q=kovacs');
    check('CSP: a bar gets its width from the bar controller', (await cp.locator('[data-controller~=bar][data-bar-w-value]').count()) === 0 || (await cp.locator('[data-controller~=bar][data-bar-w-value]').first().evaluate((el) => el.style.width)) !== '', String(bar?.status()));
    await csp.close();
}

const context = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
const page = await context.newPage();
page.setDefaultTimeout(8000);
await go(page, BASE + '/');
await page.evaluate(() => { window.__same = true; });

// 1. results in place while typing
await page.click('input[type=search]');
await page.keyboard.type('mouse', { delay: 50 });
await page.waitForSelector('#results .hit-row');
check('results appear while typing', (await page.locator('#results .hit-row').count()) > 0);
check('without a navigation', await page.evaluate(() => window.__same === true));
check('the address follows', page.url().includes('q=mouse'), page.url());
check('the speed of the search is shown', (await page.locator('#results .stat-value').count()) === 1);

// 2. the clear button
await page.click('.search-field .clear');
await page.waitForFunction(() => document.querySelectorAll('#results .hit-row').length === 0);
check('clear empties the field and the results', (await page.inputValue('input[type=search]')) === '' && (await page.locator('#results .hit-row').count()) === 0);
check('clear leaves the cursor in the field', await page.evaluate(() => document.activeElement?.matches('input[type=search]') === true));

// 3. the "/" shortcut
await page.evaluate(() => document.activeElement?.blur());
await page.keyboard.press('/');
check('"/" focuses the field', await page.evaluate(() => document.activeElement?.matches('input[type=search]') === true));

// 4. the suggestion panel with the keyboard
await page.keyboard.type('wireless mou', { delay: 50 });
await page.waitForSelector('.suggest-panel:not([hidden]) .suggest-item');
const items = await page.locator('.suggest-panel .suggest-item').count();
check('the panel offers completions', items > 0, String(items));
check('combobox: the field names its popup (aria-controls) and the options have ids', await page.evaluate(() => {
    const input = document.querySelector('input[type=search]');
    const panel = document.getElementById(input.getAttribute('aria-controls'));
    return panel !== null && panel.getAttribute('role') === 'listbox' && [...panel.querySelectorAll('[role=option]')].every((o) => o.id !== '');
}));
check('combobox: the headings are groups named by their heading, inside the listbox', await page.evaluate(() => {
    const groups = [...document.querySelectorAll('.suggest-panel [role=group]')];
    return groups.length > 0 && groups.every((g) => document.getElementById(g.getAttribute('aria-labelledby'))?.textContent !== '' && g.querySelector('[role=option]') !== null);
}));
check('combobox: the home page offers the completions only (the categories are the facets next to the results)', await page.evaluate(() => [...document.querySelectorAll('.suggest-panel .suggest-heading')].map((h) => h.textContent).join() === 'Searches'));
check('combobox: the panel is opaque', await page.evaluate(() => /^rgb\(/.test(getComputedStyle(document.querySelector('.suggest-panel')).backgroundColor)));
await page.keyboard.press('ArrowDown');
check('ArrowDown marks the first item', await page.evaluate(() => document.querySelector('.suggest-item.is-active') !== null));
check('combobox: and the field points at it (aria-activedescendant)', await page.evaluate(() => document.querySelector('input[type=search]').getAttribute('aria-activedescendant') === document.querySelector('.suggest-item.is-active')?.id));
const typedText = await page.inputValue('input[type=search]');
await page.keyboard.press('Escape');
check('Escape closes the panel', await page.evaluate(() => document.querySelector('.suggest-panel')?.hidden === true));
check('combobox: and leaves the text in the field (it does not empty it, which would leave the results of a gone text)', (await page.inputValue('input[type=search]')) === typedText && (await page.evaluate(() => !document.querySelector('input[type=search]').hasAttribute('aria-activedescendant'))));
await page.keyboard.press('Escape');
check('combobox: Escape with the panel closed does not empty the field either', (await page.inputValue('input[type=search]')) === typedText);

// 5. a facet narrows the search
await page.fill('input[type=search]', 'mouse');
await page.waitForSelector('#results .facet a');
await page.click('#results .facet a >> nth=0');
await idle(page);
check('a facet narrows the search', /(category|stock)=/.test(page.url()), page.url());
check('and shows the chosen filter as a token', (await page.locator('.token').count()) > 0);

// 6. the Speed view
await go(page, BASE + '/?q=mouse');
await page.click('.segmented a >> text=Speed');
await page.waitForSelector('.speed-bars');
check('Speed shows the bars', (await page.locator('.speed-row').count()) >= 2);
// the page does not wait for the measuring: this search's own time is there at once while the comparison is still being measured
const measuring = await context.newPage();
await measuring.route('**/speed/ilike*', async (route) => { await new Promise((resolve) => setTimeout(resolve, 3000)); await route.continue(); });
await measuring.goto(BASE + '/?q=mouse&view=speed', { waitUntil: 'load', timeout: 20000 });
check('speed: the page shows the time of this search at once, while the comparison is still being measured', (await measuring.locator('.speed-bars [aria-busy=true] .speed-row .speed-value').first().innerText()).includes(' ms') && (await measuring.locator('.speed-factor').count()) === 0);
await measuring.waitForSelector('.speed-factor', { timeout: 20000 });
check('speed: and then the bars hold the measured medians and the factor', (await measuring.locator('.speed-bars .speed-row').count()) === 2);
await measuring.close();

// 7. waiting on the server looks the same everywhere: the field shows a spinner and the region dims (aria-busy is the signal)
const slow = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
const p3 = await slow.newPage();
p3.setDefaultTimeout(30000);
await p3.route('**/*', async (route) => {
    const r = route.request();
    if (r.headers()['x-requested-with'] === 'fetch' || r.url().includes('/_components/')) {
        await new Promise((resolve) => setTimeout(resolve, 1200));
    }
    await route.continue();
});
const spinnerShown = (page) => page.evaluate(() => {
    const el = document.querySelector('.field-spinner');
    return el !== null && parseFloat(getComputedStyle(el).opacity) > 0.5;
});
const pillSays = (page, text) => page.evaluate((t) => { const el = document.querySelector('.nav-status'); return parseFloat(getComputedStyle(el).opacity) > 0.5 && el.textContent.includes(t); }, text);
const barShown = (page) => page.evaluate(() => parseFloat(getComputedStyle(document.querySelector('.topbar')).opacity) > 0.5);
await go(p3, BASE + '/?q=mouse');
await p3.fill('input[type=search]', 'mouse pad');
await p3.waitForSelector('#results[aria-busy="true"]');
await p3.waitForTimeout(500);
check('home: while the search runs the field shows a spinner', await spinnerShown(p3));
check('home: and the bar runs along the top', await barShown(p3));
check('home: and the page dims, the field included', await p3.evaluate(() => parseFloat(getComputedStyle(document.querySelector('.hero h1')).opacity) < 0.9 && parseFloat(getComputedStyle(document.querySelector('.search-field')).opacity) < 0.9));
check('home: and the status pill says what is going on', await pillSays(p3, 'Searching for mouse pad'));
check('home: and the results dim', await p3.evaluate(() => parseFloat(getComputedStyle(document.querySelector('#results')).opacity) < 0.9));
await p3.waitForSelector('#results:not([aria-busy="true"])');
await p3.waitForTimeout(500);
check('home: afterwards both are gone', !(await spinnerShown(p3)) && (await p3.evaluate(() => parseFloat(getComputedStyle(document.querySelector('#results')).opacity) > 0.95)));

await go(p3, BASE + '/tune?q=mouse');
await p3.waitForSelector('.layout');
await p3.fill('.pane input[type=search]', 'mouse pad');
await p3.waitForSelector('.layout[aria-busy="true"]');
await p3.waitForTimeout(600);
check('tune: while it updates the field shows a spinner', await spinnerShown(p3));
check('tune: and the bar runs along the top', await barShown(p3));
check('tune: and the status pill is shown', await pillSays(p3, 'Updating'));
check('tune: and the settings dim', await p3.evaluate(() => parseFloat(getComputedStyle(document.querySelector('.settings')).opacity) < 0.9));
check('tune: and the results dim', await p3.evaluate(() => parseFloat(getComputedStyle(document.querySelector('.panels')).opacity) < 0.9));
await p3.waitForSelector('.layout:not([aria-busy="true"])');

// 8. a navigation: the top bar runs and the page dims. Playwright cannot evaluate while a navigation is pending, so the page
// records what it looked like in sessionStorage.
await p3.addInitScript(() => {
    new MutationObserver(() => {
        if (document.documentElement.hasAttribute('data-navigating')) {
            setTimeout(() => { sessionStorage.setItem('nav', getComputedStyle(document.querySelector('.topbar')).opacity); sessionStorage.setItem('after', getComputedStyle(document.body, '::after').content === 'none' ? 'none' : 'spin'); }, 400);
        }
    }).observe(document, { attributes: true, subtree: true, attributeFilter: ['data-navigating'] });
});
await go(p3, BASE + '/');
await p3.route('**/relevance*', async (route) => { await new Promise((resolve) => setTimeout(resolve, 1500)); await route.continue(); });
await p3.click('.nav a >> text=Relevance');
await p3.waitForURL('**/relevance*');
const seen = (await p3.evaluate(() => sessionStorage.getItem('nav'))) ?? '';
check('a link: the page is marked as navigating and the top bar is visible', parseFloat(seen) > 0.5, seen);

// leaving a page without a search field (the wizard) shows a spinner of its own
await p3.unrouteAll();
await go(p3, BASE + '/under-the-hood/wizard');
await p3.route('**/relevance*', async (route) => { await new Promise((resolve) => setTimeout(resolve, 1500)); await route.continue(); });
await p3.click('.nav a >> text=Relevance');
await p3.waitForURL('**/relevance*');
check('a page without a field shows a spinner of its own while it loads', (await p3.evaluate(() => sessionStorage.getItem('after'))) === 'spin');

// 9. the Under the hood menu lists the benchmark, the synonyms, the analytics and the security page
await p3.unrouteAll();
await go(p3, BASE + '/');
await p3.click('.nav .menu:not(.menu-linkage) summary');
const labels = (await p3.locator('.menu:not(.menu-linkage) .menu-panel a').allTextContents()).map((t) => t.trim());
check('the menu lists wizard, benchmark, doctor, observability, synonyms, analytics, security', ['Config wizard', 'Benchmark', 'Doctor', 'Observability', 'Synonyms', 'Analytics', 'Security'].every((l) => labels.includes(l)), labels.join(', '));

// the search log: a search typed and left alone (no Enter: the live search repeats it silently after 1.5 s, and that one is logged)
// shows up on the Analytics page, the requests of the live search while typing do not. The words are unique to this run (the page lists the top 15 of the last seven days, and an
// earlier run's rows must not satisfy the check; `outrank` below makes them top entries on a used stack): "mouse" plus a random suffix, which the search tolerates (it still finds mice), and
// a nonsense word that finds nothing. Each is searched three times so it outranks the single searches of other visitors on a
// shared demo database (the tables sort by the number of searches). The log is written after the response: poll.
// letters only: a number could fuzzy-match a product name such as "Smart screwdriver 9997" and the nonsense word would find something
const suffix = Array.from({ length: 4 }, () => String.fromCharCode(97 + Math.floor(Math.random() * 26))).join('');
const found = `mouse${suffix}`;
const nothing = `qzxv${suffix}9`;
await go(page, BASE + '/');
for (const q of [found, nothing]) {
    for (let i = 0; i < 3; i++) {
        await page.fill('input[name=q]', '');
        await page.type('input[name=q]', q, { delay: 40 });
        await page.waitForSelector('#results');
        await page.waitForTimeout(2500); // the text settles (1.5 s after the live response) and the silent request is made
    }
}
let top = [];
let zero = [];
for (let attempt = 0; attempt < 6; attempt++) {
    await go(page, BASE + '/under-the-hood/analytics');
    const tables = page.locator('.table-card');
    top = (await tables.nth(0).locator('td code').allTextContents()).map((t) => t.trim());
    zero = (await tables.nth(1).locator('td code').allTextContents()).map((t) => t.trim());
    if (top.includes(found) && zero.includes(nothing)) break;
    await page.waitForTimeout(500);
}
// a used stack: more searches of the two words than the other entries have
if (!top.includes(found)) top = await outrank(page, found, 0);
if (!zero.includes(nothing)) zero = await outrank(page, nothing, 1);
const typedOnTheWay = [6, 7, 8].map((n) => found.slice(0, n)).concat([4, 5, 6, 7].map((n) => nothing.slice(0, n)), [nothing.slice(0, 8)]); // the fragments the live search saw, unique to this run
check('the analytics page lists the exact word that was just searched among the most searched', top.includes(found), `${found} in ${top.join(', ')}`);
check('the analytics page lists the nonsense word among the searches that found nothing', zero.includes(nothing), `${nothing} in ${zero.join(', ')}`);
check('the word that found something is not in the zero-result table', !zero.includes(found), zero.join(', '));
check('the analytics page does not list what was typed on the way', !top.concat(zero).some((t) => typedOnTheWay.includes(t)), top.concat(zero).join(', '));

// an example chip is a deliberate search: it is logged at once, by its own request, also when the visitor is on the Analytics page
// before the settle time has passed. The chips are given words unique to this run (the log is shared); three rounds of three chips,
// each click less than a second after the last, then Analytics straight away. A word typed and then left by navigation (no time to
// settle) is logged too: the pending settle is sent when the page is hidden.
const chipWords = ['a', 'b', 'c'].map((l) => `chip${l}${suffix}`);
const leftWord = `leftw${suffix}`;
await go(page, BASE + '/');
await page.evaluate((words) => document.querySelectorAll('.examples-row a.chip').forEach((chip, i) => {
    if (i < words.length) {
        chip.setAttribute('data-live-search-q-param', words[i]);
    }
}), chipWords);
for (let round = 0; round < 3; round++) {
    const started = Date.now();
    for (let i = 0; i < 3; i++) {
        await page.locator('.examples-row a.chip').nth(i).click();
    }
    if (round === 0) {
        check('three example chips are clicked less than a second apart', Date.now() - started < 1000, `${Date.now() - started} ms`);
    }
}
await go(page, BASE + '/under-the-hood/analytics'); // at once: nothing has had 1.5 s to settle
for (let round = 0; round < 3; round++) {
    await go(page, BASE + '/');
    await page.fill('input[name=q]', '');
    await page.type('input[name=q]', leftWord, { delay: 40 });
    await page.waitForSelector('#results');
    await go(page, BASE + '/under-the-hood/analytics'); // left before the settle time: the pending settle goes out as the page hides
}
let logged = [];
for (let attempt = 0; attempt < 8; attempt++) {
    await go(page, BASE + '/under-the-hood/analytics');
    const tables = page.locator('.table-card');
    logged = [];
    for (let t = 0; t < (await tables.count()); t++) {
        logged = logged.concat((await tables.nth(t).locator('td code').allTextContents()).map((x) => x.trim()));
    }
    if (chipWords.every((w) => logged.includes(w)) && logged.includes(leftWord)) break;
    await page.waitForTimeout(500);
}
check('each example chip clicked in quick succession was logged', chipWords.every((w) => logged.includes(w)), `${chipWords.join(', ')} in ${logged.join(', ')}`);
check('a word typed and left at once by navigation was logged', logged.includes(leftWord), `${leftWord} in ${logged.join(', ')}`);
check('there is no "/ to search" hint in the toolbar', (await p3.locator('.toolbar-hint').count()) === 0);

// the SQL of the Tune page wraps instead of scrolling sideways
await go(page, BASE + '/tune?q=mouse');
await page.click('label[for=view-sql]');
await page.waitForSelector('.panel-sql pre');
check('the SQL wraps instead of scrolling sideways', await page.evaluate(() => [...document.querySelectorAll('.panel-sql pre')].every((pre) => pre.scrollWidth <= pre.clientWidth + 1)));

// the library's highlight is markup (<mark>), on every list of products, never visible tags
for (const [path, selector] of [['/?q=hedphones', '#results .hit-row'], ['/relevance?q=mouse', '.hit-row'], ['/languages?lang=fr&q=chevaux', '.hit-row'], ['/tune?q=mouse', '.hit-row']]) {
    await go(page, BASE + path);
    await page.waitForSelector(selector);
    const titles = await page.locator(`${selector} .row-title`).allInnerTexts();
    check(`highlights are markup, not visible tags: ${path}`, (await page.locator(`${selector} mark`).count()) > 0 && !titles.some((t) => /<\/?mark>/.test(t)), titles.slice(0, 2).join(' | '));
}

// the ranking profile `popular` of the configuration is a starting point in Tune: its values land in the sliders
await go(page, `${BASE}/tune?q=mouse`);
await page.click('.profile-chips .chip >> text=popular');
const sliderValue = (label) => page.evaluate((l) => [...document.querySelectorAll('.slider')].find((s) => s.innerText.trim().startsWith(l))?.querySelector('input').value, label);
await page.waitForFunction(() => [...document.querySelectorAll('.slider')].find((s) => s.innerText.trim().startsWith('Recency half-life'))?.querySelector('input').value === '60', null, { timeout: 15000 });
check('tune: the popular profile fills the sliders from the configuration', (await sliderValue('Popularity boost')) === '0.03' && (await sliderValue('Recency half-life')) === '60');

// both stock chips of Tune narrow the search
await go(page, BASE + '/tune?q=mouse');
await page.waitForSelector('.facets .chip');
const chipCount = async (name) => Number((await page.locator('.facets .chip', { hasText: name }).first().innerText()).replace(/\D+/g, ' ').trim().split(' ').pop());
const before = await chipCount('Out of stock');
await page.click('.facets .chip >> text=Out of stock');
await page.waitForSelector('.facets .chip[aria-pressed=true]');
check('the out of stock chip is a button that narrows the search', (await page.locator('.facets .chip[aria-pressed=true]').innerText()).startsWith('Out of stock') && before > 0);

// Tune starts with a query that every group of settings reacts to (twelve projectors, sql/demo_additions.sql), and the example chips put the other ones in
await go(page, BASE + '/tune');
await page.waitForSelector('.panel-results .hit-row');
const moveSlider = async (id, value) => {
    const answered = page.waitForResponse((r) => r.url().includes('_components'), { timeout: 20000 });
    await page.evaluate(([i, v]) => { const el = document.getElementById('in-' + i); el.value = v; el.dispatchEvent(new Event('input', { bubbles: true })); }, [id, value]);
    await answered;
    await page.waitForTimeout(500);
};
const tuneTitles = async () => (await page.locator('.panel-results .row-title').allInnerTexts()).slice(0, 8).map((t) => t.trim());
const tuneHits = async () => (await page.locator('.summary .stat-caption').innerText()).replace(/\s+/g, ' ').trim();
const projectors = await tuneTitles();
check('tune: starts with `projector`, twelve hits, the plain "Projector" first', (await page.inputValue('input[type=search]')) === 'projector' && /^12 hits/.test(await tuneHits()) && projectors[0] === 'Projector', projectors[0]);
check('tune: three example chips (title bonuses, typos, a common word)', (await page.locator('.example-chips .chip').allInnerTexts()).map((t) => t.split('\n')[0].trim()).join() === 'projector,hedphones,mouse');
await moveSlider('boost', 0.2);
const boosted = await tuneTitles();
check('tune: the popularity boost reorders the projectors (the most popular one is first)', boosted.join() !== projectors.join() && boosted[0] === 'Laser 4K Home Cinema Projector', boosted.join(' | '));
await moveSlider('boost', 0);
await moveSlider('exactBonus', 0);
check('tune: without the exact title bonus the plain "Projector" falls behind the titles that start with it', (await tuneTitles()).indexOf('Projector') === 4);
await moveSlider('exactBonus', 0.5);
await page.click('.example-chips .chip >> text=hedphones');
await page.waitForFunction(() => document.querySelector('input[type=search]').value === 'hedphones');
await page.waitForFunction(() => /typo tolerant/.test(document.querySelector('.summary .stat-caption')?.innerText ?? ''), null, { timeout: 20000 });
check('tune: the typos chip searches `hedphones` and finds the headphones', /^[1-9][\d,]*\+? hits/.test(await tuneHits()) && (await tuneTitles())[0].includes('headphones'));
await moveSlider('fuzzy', 0);
check('tune: Fuzzy weight 0 leaves the typo search without a hit', /^0 hits/.test(await tuneHits()));
await go(page, BASE + '/tune?q=mouse');
await page.waitForSelector('.panel-results .hit-row');
await moveSlider('candidateLimit', 100);
check('tune: the candidate limit shows in the total ("100+")', /^100\+ hits/.test(await tuneHits()), await tuneHits());

/// the wizard's sample configuration: one button loads a complete definition (validated by the library's loader), shown as YAML, builder and attributes, and Tune starts from it
await go(page, BASE + '/under-the-hood/wizard');
check('wizard: a "Load the sample configuration" button is offered', (await page.getByRole('link', { name: 'Load the sample configuration' }).count()) === 1);
await page.getByRole('link', { name: 'Load the sample configuration' }).click();
await idle(page);
await page.waitForSelector('#code');
const sampleYaml = await page.locator('#code ~ details pre').first().innerText();
check('wizard sample: the YAML has the fields, filters, profiles and grouped thresholds', /fields:/.test(sampleYaml) && /fuzzy: true/.test(sampleYaml) && /filters:/.test(sampleYaml) && /exact_bonus: 0\.8/.test(sampleYaml) && /popular:/.test(sampleYaml) && /candidates: 3000/.test(sampleYaml), sampleYaml.slice(0, 120));
check('wizard sample: the page says what each part does and has no error', (await page.locator('#decisions ~ ul .row').count()) >= 10 && (await page.locator('.callout.is-bad').count()) === 0);
check('wizard sample: builder and attributes are there too (attributes explain why they cannot express it)', /RankingProfile/.test(await page.locator('details pre').nth(1).textContent()) && /cannot express/.test(await page.locator('details pre').nth(2).textContent()));
await page.getByRole('link', { name: 'Tune it' }).click();
await page.waitForSelector('.panel-results .hit-row');
check('tune: Tune it starts the sliders from the sample (profile and thresholds)', (await sliderValue('Exact title bonus')) === '0.8' && (await sliderValue('Fuzzy weight')) === '0.4' && (await sliderValue('Min relevance')) === '0.02' && (await sliderValue('Candidate limit')) === '3000' && (await sliderValue('Fallback below')) === '8');
await go(page, BASE + '/tune');
await page.click('.profile-chips .chip >> text=sample');
await page.waitForFunction(() => [...document.querySelectorAll('.slider')].find((s) => s.innerText.trim().startsWith('Recency half-life'))?.querySelector('input').value === '45', null, { timeout: 15000 });
check('tune: the "sample" chip fills the sliders too', (await sliderValue('Popularity boost')) === '0.02' && (await sliderValue('Recency')) === '0.15');


// ---- one address, one vocabulary, one filter pattern, on Tune, ERP, Search and the pages around them
{
    const consistency = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
    const page = await consistency.newPage();
    page.setDefaultTimeout(30000);
    const search = () => new URL(page.url()).search;
    const live = async (name = '') => {
        const r = await page.waitForResponse((x) => x.url().includes('_components/Playground' + (name ? '/' + name : '')), { timeout: 30000 });
        await page.waitForTimeout(300);

        return r;
    };

    // Tune: the address holds only what differs from the default, the readouts equal the sliders, a reload reproduces the page
    await go(page, BASE + '/tune');
    await page.waitForSelector('.panel-results .hit-row');
    check('tune: the default page has no parameter in its address', search() === '', search());
    let done = live('startFrom');
    await page.click('.profile-set .chip >> text=popular');
    await done;
    const readouts = () => page.evaluate(() => [...document.querySelectorAll('.slider')].filter((s) => s.querySelector('output').textContent.trim() !== s.querySelector('input').value).map((s) => s.querySelector('.slider-name').innerText.trim()));
    check('tune: every readout equals its slider after "Start from popular"', (await readouts()).length === 0, (await readouts()).join());
    check('tune: the address holds only what differs from the default', search() === '?boost=0.03&recency=0.3&halfLife=60', search());
    check('tune: the chip of the profile in force is pressed', (await page.getAttribute('.profile-set .chip >> text=popular', 'aria-pressed')) === 'true' && (await page.getAttribute('.profile-set .chip >> text=default', 'aria-pressed')) === 'false');
    await go(page, page.url());
    check('tune: a reload reproduces the page (sliders, readouts, pressed chip)', (await page.inputValue('#in-boost')) === '0.03' && (await readouts()).length === 0 && (await page.getAttribute('.profile-set .chip >> text=popular', 'aria-pressed')) === 'true');
    done = live('startFrom');
    await page.click('.profile-set .chip >> text=sample');
    await done;
    check('tune: after "Start from sample" the readouts follow too', (await readouts()).length === 0 && (await page.getAttribute('.profile-set .chip >> text=sample', 'aria-pressed')) === 'true');
    done = live('startFrom');
    await page.click('.profile-set .chip >> text=default');
    await done;
    check('tune: back to default: the address is empty again', search() === '', search());

    // Tune: filters (stock and category as on the search page), tokens, "Clear all", Back and Forward
    await go(page, BASE + '/tune?q=mouse');
    await page.waitForSelector('.facets .chip');
    const histBefore = await page.evaluate(() => history.length);
    done = live('pickStock');
    await page.click('.facets .chip >> text=In stock');
    await done;
    check('tune: the stock facet puts `stock=in` (one value) into the address', search() === '?q=mouse&stock=in', search());
    done = live('pickCategory');
    await page.click('.facets .chip:not([aria-pressed=true]) >> nth=0');
    await done;
    check('tune: a category adds `category`, and no default parameter appears', /category=/.test(search()) && /stock=in/.test(search()) && !/exactCounts|fuzzyMode|text=|query/.test(search()), search());
    const tuneTokens = (await page.locator('.token').allInnerTexts()).map((t) => t.trim());
    check('tune: the tokens are worded like on the other pages and offer "Clear all"', /^Category: /.test(tuneTokens[0]) && tuneTokens[1] === 'In stock' && tuneTokens[2] === 'Clear all', tuneTokens.join('|'));
    check('tune: two discrete actions are two history entries', (await page.evaluate(() => history.length)) === histBefore + 2, String(await page.evaluate(() => history.length)));
    done = live('clearFilters');
    await page.click('.token >> text=Clear all');
    await done;
    check('tune: "Clear all" leaves no default parameter in the address', search() === '?q=mouse', search());
    await page.goBack();
    await page.waitForSelector('.token');
    check('tune: Back restores the filters', /stock=in/.test(search()) && (await page.locator('.token').count()) >= 2, search());
    await page.goForward();
    await page.waitForFunction(() => !document.querySelector('.token'));
    check('tune: Forward clears them again', search() === '?q=mouse', search());
    const entries = await page.evaluate(() => history.length);
    await page.fill('input[type=search]', 'mouse pad');
    await live();
    check('tune: typing rewrites the address and adds no history entry', (await page.evaluate(() => history.length)) === entries && search() === '?q=mouse+pad', search());

    // Tune: the SQL view and the thresholds are in the address too
    await go(page, BASE + '/tune');
    await page.waitForSelector('.panel-results .hit-row');
    await page.click('label[for=view-sql]');
    check('tune: the SQL view is in the address', search() === '?view=sql', search());
    await go(page, page.url());
    check('tune: and a reload shows it', await page.isChecked('#view-sql'));
    done = live();
    await page.selectOption('#in-fuzzyMode', 'always');
    await done;
    check('tune: fuzzy mode and the view are both in the address', /fuzzyMode=always/.test(search()) && /view=sql/.test(search()), search());
    await go(page, BASE + '/tune?query=mouse');
    check('tune: the old `query` still works (it becomes `q`)', search() === '?q=mouse', search());

    // ERP: the address of the box, links built from the whole state, Back and Forward
    await go(page, BASE + '/erp?q=fo');
    await page.waitForSelector('#results .facet a');
    await page.selectOption('select[name=created]', '2026');
    await page.waitForFunction(() => location.search.includes('created=2026'));
    check('erp: the box is in the address, with no empty value', search() === '?q=fo&created=2026', search());
    await page.uncheck('input[type=checkbox][name=best]');
    await page.waitForFunction(() => location.search.includes('best=0'));
    check('erp: unticked: one `best` value (0)', search() === '?q=fo&created=2026&best=0', search());
    await page.check('input[type=checkbox][name=best]');
    await page.waitForFunction(() => !location.search.includes('best'));
    check('erp: ticked again (the default): no `best`', search() === '?q=fo&created=2026', search());
    await page.uncheck('input[type=checkbox][name=best]');
    await page.waitForFunction(() => location.search.includes('best=0'));
    const facetHref = await page.getAttribute('#results .facet a >> nth=0', 'href');
    check('erp: a facet link is built from the whole state (created, best)', /created=2026/.test(facetHref) && /best=0/.test(facetHref) && /city=/.test(facetHref), facetHref);
    await page.click('#results .facet a >> nth=0');
    await idle(page);
    check('erp: after the click every filter is still in force', /created=2026/.test(search()) && /best=0/.test(search()) && (await page.locator('#results .token').count()) === 3, search());
    const erpTokens = (await page.locator('#results .token').allInnerTexts()).map((t) => t.trim());
    check('erp: tokens like the other pages: "City: X", "Created in 2026", "Clear all"', /^City: /.test(erpTokens[0]) && erpTokens[1] === 'Created in 2026' && erpTokens[2] === 'Clear all', erpTokens.join('|'));
    const tokenHref = await page.getAttribute('#results .token >> nth=0', 'href');
    check('erp: a token lifts only itself', /created=2026/.test(tokenHref) && !/city=/.test(tokenHref), tokenHref);
    await page.click('#results .token-clear');
    await idle(page);
    check('erp: "Clear all" lifts the filters; the text and the people options stay', search() === '?q=fo&best=0', search());
    await go(page, BASE + '/erp?q=fo');
    const erpEntries = await page.evaluate(() => history.length);
    await page.click('.examples-row a >> nth=1');
    await page.waitForFunction(() => document.querySelector('input[name=q]').value !== 'fo');
    check('erp: an example is a history entry of its own and is marked as the current one', (await page.evaluate(() => history.length)) === erpEntries + 1 && (await page.locator('.examples-row a[aria-current]').count()) === 1);
    await page.goBack();
    await page.waitForFunction(() => document.querySelector('input[name=q]').value === 'fo');
    check('erp: Back restores the search before the example', search() === '?q=fo', search());
    await go(page, BASE + '/erp?tab=combined&q=fo');
    await page.fill('input[name=q]', 'fo ');
    await page.waitForTimeout(900);
    check('erp: the default mode and tab are not in the address after typing', !/mode=/.test(search()) && !/tab=people/.test(search()), search());

    // Search: the same names and the same tokens
    await go(page, BASE + '/?q=mouse&cat=Computers&stock=1');
    check('search: the older `cat` and `stock=1` still work', (await page.locator('#results .token').count()) === 3);
    const searchTokens = (await page.locator('#results .token').allInnerTexts()).map((t) => t.trim());
    check('search: the same wording as Tune and ERP', searchTokens[0] === 'Category: Computers' && searchTokens[1] === 'In stock' && searchTokens[2] === 'Clear all', searchTokens.join('|'));
    await page.click('#results .token-clear');
    await idle(page);
    check('search: "Clear all" leaves only the text', search() === '?q=mouse', search());
    await page.click('#results .facet a >> text=In stock');
    await idle(page);
    check('search: the stock value is `in` and the chosen facet value is current', search() === '?q=mouse&stock=in' && (await page.locator('#results .facet a[aria-current]').count()) === 1, search());

    await go(page, BASE + '/?q=mouse');
    const homeEntries = await page.evaluate(() => history.length);
    await page.click('.examples-row a >> nth=1');
    await page.waitForFunction(() => document.querySelector('input[name=q]').value !== 'mouse');
    check('search: an example is a history entry of its own and is marked as the current one', (await page.evaluate(() => history.length)) === homeEntries + 1 && (await page.locator('.examples-row a[aria-current]').count()) === 1);
    await page.goBack();
    await page.waitForFunction(() => document.querySelector('input[name=q]').value === 'mouse');
    check('search: Back restores the search before the example', search() === '?q=mouse', search());

    // the wizard keeps the loaded sample, the security page has the clear button and the spinner, no link carries a default
    await go(page, BASE + '/under-the-hood/wizard?sample=1');
    await page.selectOption('select[name=language]', 'german');
    await idle(page);
    check('wizard: changing the language keeps the sample loaded', /sample=1/.test(search()) && (await page.locator('#sample-title').innerText()).includes('is loaded'), search());
    await go(page, BASE + '/under-the-hood/security?as=ada&q=salary');
    check('security: the clear button and the busy spinner are there', (await page.locator('.search-field .clear').count()) === 1 && (await page.locator('.search-field .field-spinner').count()) === 1);
    await page.click('.search-field .clear');
    await page.waitForFunction(() => !location.search.includes('q='));
    check('security: the clear button leaves the search', !search().includes('q='), search());
    for (const [path, pattern, what] of [['/languages', /lang=en\b/, 'lang=en'], ['/under-the-hood/synonyms', /index=catalog/, 'index=catalog'], ['/under-the-hood/analytics', /=(&|#|$)/, 'an empty parameter']]) {
        await go(page, BASE + path);
        const bad = await page.$$eval('main a[href^="/"]', (as, p) => as.map((a) => a.getAttribute('href')).filter((h) => new RegExp(p).test(h)), pattern.source);
        check(`${path}: no link carries ${what}`, bad.length === 0, bad.slice(0, 3).join());
    }

    // a finger needs 32 px
    const fingers = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
    const pp = await fingers.newPage();
    pp.setDefaultTimeout(30000);
    const small = (selector) => pp.$$eval(selector, (els) => els.filter((e) => e.offsetParent !== null).map((e) => [Math.round(e.getBoundingClientRect().height), (e.textContent || e.getAttribute('aria-label') || '').trim().slice(0, 24)]).filter(([h]) => h < 32));
    await go(pp, BASE + '/tune?q=mouse&stock=in&category=Mice');
    await pp.waitForSelector('.facets .chip');
    for (const selector of ['.chip', '.token', '.tip-btn', '.footer-links a']) {
        const found = await small(selector);
        check(`phone: tune ${selector} is at least 32px high`, found.length === 0, JSON.stringify(found.slice(0, 3)));
    }
    await go(pp, BASE + '/erp?q=fo');
    await pp.waitForSelector('#results .row');
    for (const selector of ['.chip', '#results .row-title a']) {
        const found = await small(selector);
        check(`phone: erp ${selector} is at least 32px high`, found.length === 0, JSON.stringify(found.slice(0, 3)));
    }
    await go(pp, BASE + '/?q=mouse&stock=in');
    for (const selector of ['.chip', '.token']) {
        const found = await small(selector);
        check(`phone: search ${selector} is at least 32px high`, found.length === 0, JSON.stringify(found.slice(0, 3)));
    }
    await consistency.close();
    await fingers.close();
}

// a failing live search keeps the old results and says so in one quiet line, which goes away with the next answer
await go(page, BASE + '/?q=mouse');
await page.route('**/*', (route) => (route.request().headers()['x-requested-with'] === 'fetch' && !route.request().headers()['x-settled'] ? route.fulfill({ status: 500, body: 'boom' }) : route.continue()));
await page.fill('input[name=q]', 'mouse pad');
await page.waitForSelector('.live-error:not([hidden])');
check('a failed live search keeps the old results and shows a quiet notice', (await page.locator('#results .hit-row').count()) > 0 && /Could not update the results/.test(await page.locator('.live-error').innerText()));
await page.unrouteAll({ behavior: 'ignoreErrors' });
await page.fill('input[name=q]', 'mouse');
await page.waitForSelector('.live-error', { state: 'hidden' });
check('and the notice goes away with the next answer', (await page.locator('#results .hit-row').count()) > 0);

// the error pages are the demo's own: the shell, the navigation and a way back, with the right status
const missing = await page.goto(`${BASE}/no-such-page`, { waitUntil: 'load' });
check('a missing page is a branded 404 with the navigation and a way back', missing?.status() === 404 && (await page.locator('main h1').innerText()) === 'Page not found' && (await page.locator('nav.nav').count()) === 1 && (await page.locator('main a[href="/"]').count()) > 0);

// 10. a phone: the tab bar is at the bottom of the screen
const phone = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
const p2 = await phone.newPage();
await go(p2, BASE + '/');
const box = await p2.locator('nav.nav').boundingBox();
check('on a phone the navigation is a tab bar at the bottom', box !== null && box.y > 700, JSON.stringify(box));
const secPhone = await phone.newPage();
await go(secPhone, BASE + '/under-the-hood/security?as=hana&q=menu');
check('security on a phone: a select instead of the row of five buttons', (await secPhone.locator('.viewer-select select').isVisible()) && !(await secPhone.locator('.viewer-links').isVisible()) && (await secPhone.locator('.viewer-select select').inputValue()) === 'hana');
await Promise.all([secPhone.waitForURL(/as=eve/), secPhone.selectOption('.viewer-select select', 'eve')]);
check('and choosing a viewer in it changes the viewer and keeps the search', /q=menu/.test(secPhone.url()) && (await secPhone.locator('.callout.is-bad').count()) === 1);
await secPhone.close();
await p2.click('.nav .menu:not(.menu-linkage) summary');
check('the menu opens upwards from the tab bar', (await p2.locator('.menu:not(.menu-linkage) .menu-panel a').first().boundingBox())?.y < box.y);
const menuLink = await p2.locator('.menu:not(.menu-linkage) .menu-panel a').first().evaluate((a) => ({ size: parseFloat(getComputedStyle(a).fontSize), dir: getComputedStyle(a).flexDirection, panel: getComputedStyle(a.parentElement).backgroundColor, height: a.getBoundingClientRect().height }));
check('on a phone the links of the menu are rows of normal size, not tab-bar captions', menuLink.size >= 15 && menuLink.dir === 'row' && menuLink.height >= 44, JSON.stringify(menuLink));
check('and the panel is opaque', /^rgb\(/.test(menuLink.panel), menuLink.panel);

// 11. the Security page (docs/security.md): who searches decides what a search may see. A fresh browser context, so the viewer chosen on the
// page (kept in the session) is its own. The limit is 8 searches in 10 seconds; reset=1 forgets the viewer's searches of the window
// (demo only), so a re-run is never refused by the previous one. The rate-limit checks come last: they spend Ada's eight searches, and
// the six searches are made in one go (the first four without rendering the page) so they fit in the window.
const secContext = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
const sec = await secContext.newPage();
sec.setDefaultTimeout(8000);
const viewing = (q, as, extra = '') => `${BASE}/under-the-hood/security?as=${as}&q=${q}${extra}`;
const sqlOf = async (p) => (await p.locator('.disclosure pre').allTextContents()).join(' ');

// a first visit opens on Ada and an answer, not on a refusal; Anonymous is the last choice; there is one reset button at a time
const fresh = await (await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' })).newPage();
await go(fresh, `${BASE}/under-the-hood/security?q=menu`);
check('security: a first visit is Ada, with an answer and no refusal', (await fresh.locator('.viewer-links [aria-current]').innerText()) === 'Ada' && (await fresh.locator('.callout.is-bad').count()) === 0 && (await fresh.locator('.hit-row').count()) > 0);
check('security: Anonymous is the last choice', (await fresh.locator('.viewer-links a').last().innerText()) === 'Anonymous');
check('security: the reset button is shown once on the page', (await fresh.locator('a.button', { hasText: 'Reset the count' }).count()) === 1);
await fresh.context().close();

await go(sec, viewing('salary', 'hana', '&reset=1'));
check('security: HR finds notes by a word that is only in the hidden field', (await sec.locator('.hit-row').count()) > 0);
check('security: and the highlight shows the confidential text', /salary/i.test(await sec.locator('.hit-row .row-sub:has-text("Confidential") mark').first().innerText()));

await go(sec, viewing('salary', 'ada', '&reset=1'));
check('security: an ordinary viewer finds nothing with that word', (await sec.locator('.hit-row').count()) === 0 && (await sec.locator('text=Nothing found').count()) === 1);
const adaSql = await sqlOf(sec);
check('security: and the SQL she ran has no column of the hidden field', adaSql.includes('t_title') && !adaSql.includes('confidential'), adaSql.slice(0, 200));

const flagsOf = async (p) => (await p.locator('.hit-row .flag').allTextContents()).map((t) => t.trim());
await go(sec, viewing('budget', 'ada'));
const acme = await flagsOf(sec);
check('security: a viewer of Acme sees the notes of Acme only', acme.length > 0 && acme.every((c) => c === 'Acme'), acme.join(', '));
await go(sec, viewing('budget', 'bob'));
const globex = await flagsOf(sec);
check('security: a viewer of Globex sees the notes of Globex only', globex.length > 0 && globex.every((c) => c === 'Globex'), globex.join(', '));

await go(sec, viewing('budget', 'hana'));
await go(sec, `${BASE}/under-the-hood/security?q=menu`);
check('security: the chosen viewer is kept in the session', (await sec.locator('.segmented [aria-current]').innerText()).startsWith('Hana'));

await go(sec, viewing('budget', 'anonymous'));
check('security: an anonymous visitor is refused with an explanation, not an error page', /Refused/.test(await sec.locator('.callout.is-bad').innerText()) && (await sec.locator('.hit-row').count()) === 0);
check('security: the anonymous refusal explains that the tenant check comes before the authorization', /tenant check comes before the authorization/.test(await sec.locator('.callout.is-bad').innerText()));
await go(sec, viewing('budget', 'eve'));
const denied = await sec.locator('.callout.is-bad').innerText().catch(() => '');
check('security: a signed-in guest without ROLE_USER gets the AccessDenied card and no result list', /not granted to this actor: Eve \(guest\) has no ROLE_USER/.test(denied) && denied.includes('AccessDenied') && (await sec.locator('.hit-row').count()) === 0, denied);
await go(sec, viewing('budget', 'anonymous'));
const homeResponse = await sec.goto(`${BASE}/?q=mouse`, { waitUntil: 'load' });
await sec.waitForSelector('#results .hit-row');
check('security: the other pages never ask for a viewer: the home page works for an anonymous visitor', homeResponse?.status() === 200 && (await sec.locator('#results .hit-row').count()) > 0);

await go(sec, viewing('menu', 'ada', '&reset=1'));
for (let i = 2; i <= 7; i++) await sec.request.get(viewing('menu', 'ada'));
await go(sec, viewing('menu', 'ada'));
check('security: eight searches in 10 seconds are answered', (await sec.locator('.hit-row').count()) > 0 && (await sec.locator('.callout.is-warn').count()) === 0);
await go(sec, viewing('menu', 'ada'));
const refused = await sec.locator('.callout.is-warn').innerText().catch(() => '');
check('security: the ninth is refused with the time to wait', /Too many searches: try again in\s+(\d+ seconds\s+)?\d+ s/.test(refused) && (await sec.locator('.hit-row').count()) === 0, refused);
// the wait counts down in the browser, and the card offers the reset next to it
const seconds = async () => Number((await sec.locator('[data-countdown-target=seconds]').innerText()).replace(/\D+/g, ''));
const first = await seconds();
const resetShown = await sec.locator('.callout.is-warn .button.primary.small', { hasText: 'Reset the count' }).isVisible();
await sec.waitForTimeout(1300);
const later = (await sec.locator('.callout.is-ok').count()) > 0 ? 0 : await seconds();
check('security: the wait counts down in the page, with the reset button next to it', later < first && resetShown, `${first} -> ${later}, reset button ${resetShown}`);
// past the window the card says so and a search works again
await sec.waitForSelector('.callout.is-ok', { timeout: 15000 });
check('security: at zero the card says the visitor can search again', /You can search again/.test(await sec.locator('.callout.is-ok').innerText()) && (await sec.locator('.callout.is-ok .button', { hasText: 'Search again' }).isVisible()));
await sec.click('.callout.is-ok .button >> text=Search again');
await sec.waitForSelector('.hit-row');
check('security: after the window a search is answered again', (await sec.locator('.hit-row').count()) > 0 && (await sec.locator('.callout.is-warn').count()) === 0);
await go(sec, viewing('', 'ada', '&reset=1')); // leave Ada's count at zero for whoever looks next

// 12. who searched what: the Security page's searches are in the search log with the viewer as the user (an answered one once, a refusal as a
// `denied` row), and the Analytics page lists them newest first with the masked client address. The words are unique to this run (the log is shared).
const whoQuery = (word, as) => viewing(word, as);
const adaWord = `adaq${suffix}`;
const anonWord = `anonq${suffix}`;
const eveWord = `eveq${suffix}`;
await go(sec, viewing('', 'ada', '&reset=1'));
await go(sec, whoQuery(adaWord, 'ada'));
await go(sec, whoQuery(anonWord, 'anonymous'));
await go(sec, whoQuery(eveWord, 'eve'));
const listSection = page.locator('section[aria-labelledby=who]');
const listRows = async (qs) => {
    await go(page, `${BASE}/under-the-hood/analytics${qs}`);
    const rows = [];
    for (const tr of await listSection.locator('tbody tr').all()) {
        rows.push((await tr.locator('td').allTextContents()).map((t) => t.trim().replace(/\s+/g, ' ')));
    }
    return rows; // when, who, tenant, index, query, hits, status, ip
};
const rowOf = (rows, word) => rows.filter((r) => r[4] === word);
let allRows = [];
for (let attempt = 0; attempt < 8; attempt++) {
    allRows = await listRows('');
    if ([adaWord, anonWord, eveWord].every((w) => rowOf(allRows, w).length > 0)) break;
    await page.waitForTimeout(500);
}
const adaRow = rowOf(allRows, adaWord)[0] ?? [];
const anonRow = rowOf(allRows, anonWord)[0] ?? [];
const eveRow = rowOf(allRows, eveWord)[0] ?? [];
check('who: a search of the Security page as Ada is listed with her name, her company, the intranet and "found nothing" (it answered, with no hit)', adaRow[1] === 'Ada' && adaRow[2] === 'Acme' && adaRow[3] === 'intranet' && adaRow[6] === 'found nothing', adaRow.join(' | '));
check('who: the anonymous refusal is a denied row without a user', anonRow[1] === 'anonymous' && anonRow[6] === 'denied', anonRow.join(' | '));
check('who: the refusal of Eve is a denied row with her name', eveRow[1] === 'Eve (guest)' && eveRow[6] === 'denied', eveRow.join(' | '));
check('who: the typed text of an answered search is listed once, not twice', rowOf(allRows, adaWord).length === 1, String(rowOf(allRows, adaWord).length));
const masked = (ip) => /^\d{1,3}\.\d{1,3}\.\d{1,3}\.0$/.test(ip ?? '') || /^[0-9a-f:]+::$/i.test(ip ?? '');
check('who: the client address is masked (IPv4 ends in .0, IPv6 keeps 48 bits)', masked(adaRow[7]) && masked(anonRow[7]), `${adaRow[7]} / ${anonRow[7]}`);
check('who: the newest search is first', allRows.length > 1 && allRows.every((r, i) => i === 0 || allRows[i - 1][0] >= r[0]), allRows.map((r) => r[0]).join(', '));
const adaOnly = await listRows('?who=ada');
check('who: the filter for one viewer shows only that viewer, and her search is there', adaOnly.length > 0 && adaOnly.every((r) => r[1] === 'Ada') && rowOf(adaOnly, adaWord).length === 1, adaOnly.map((r) => r[1]).join(', '));
const anonOnly = await listRows('?who=anonymous');
check('who: the filter for anonymous shows only searches without a user (the refused ones: the catalogue pages are the user (system))', anonOnly.length > 0 && anonOnly.every((r) => r[1] === 'anonymous') && rowOf(anonOnly, anonWord).length === 1 && anonOnly.every((r) => r[3] === 'intranet'), anonOnly.map((r) => `${r[1]}/${r[3]}`).join(', '));
const deniedOnly = await listRows('?status=denied');
check('who: the filter for denied shows the refusals only', deniedOnly.length > 0 && deniedOnly.every((r) => r[6] === 'denied') && rowOf(deniedOnly, eveWord).length === 1 && rowOf(deniedOnly, adaWord).length === 0, deniedOnly.map((r) => r[6]).join(', '));
const intranetOnly = await listRows('?index=intranet');
check('who: the filter for the intranet shows its searches only', intranetOnly.length > 0 && intranetOnly.every((r) => r[3] === 'intranet'), intranetOnly.map((r) => r[3]).join(', '));
check('who: the page says it is personal data, with the retention and the masking', /personal data/i.test(await listSection.innerText()) && /retention_days: 30/.test(await listSection.innerText()) && /ip: masked/.test(await listSection.innerText()));
await go(page, `${BASE}/under-the-hood/analytics?who=bob`);
check('who: the chosen filter is marked for assistive technology and a link is reachable with the keyboard', (await listSection.locator('nav[aria-label=Who] a[aria-current=true]').innerText()) === 'Bob' && (await listSection.locator('nav[aria-label=Who] a').first().evaluate((a) => a.tabIndex >= 0)));
await go(page, BASE + '/under-the-hood/observability');
check('the observability page points to who searched what', (await page.locator('a[href$="/under-the-hood/analytics#who"]').count()) === 1);

// 14. the zero-result rescue: a typo that finds nothing, and has one word of the catalogue exactly one letter away, is answered with the results
// of that word under a bar that says so ("Showing results for ..."), with a link that searches the typed text as it is (exact=1). The home page
// searches as you type, which the library never rescues, so a text that finds nothing is answered with "Searching for a correction..." and the
// browser asks at once for the rescue (no waiting for the typing to settle, no "Nothing found" in between); a word that finds results is never
// rescued while it is typed. `kpttle` (kettle) and `mpuse` (mouse) are one replaced letter in the middle of a word: typo tolerance does not find
// them, the rescue does.
const resultsSettled = async (p, fragment) => {
    await p.waitForFunction((f) => location.search.includes(f), fragment);
    await p.waitForSelector('#results:not([aria-busy="true"])');
};
await go(page, BASE + '/');
await page.click('input[type=search]');
// what the results region said, whenever it changed: "Nothing found for kpttle" must never be among it
await page.evaluate(() => {
    window.__said = [];
    new MutationObserver(() => window.__said.push(document.querySelector('#results .empty')?.innerText ?? '')).observe(document.querySelector('#results'), { childList: true, subtree: true });
});
// the settle request (the one that logs the search, 1.5 s after the last key) is held back for 8 s: the bar must not depend on it
let settleHeld = false;
await page.route('**/*', async (route) => {
    if (route.request().headers()['x-settled'] === '1' && route.request().url().includes('q=kpttle')) {
        settleHeld = true;
        await new Promise((resolve) => setTimeout(resolve, 8000));
        settleHeld = false;
    }
    await route.continue().catch(() => {});
});
await page.keyboard.type('kpttle', { delay: 50 });
const bar = page.locator('#results .corrected');
await page.waitForSelector('#results .corrected', { timeout: 6000 });
check('rescue: a typo that finds nothing shows the bar with the corrected query at once, not after the typing has settled', (await bar.count()) === 1 && /Showing results for\s+\S*kettle/.test(await bar.innerText()), (await bar.allInnerTexts()).join('|'));
await page.waitForTimeout(1800);
check('rescue: (the settle request that logs it was held back meanwhile, so the bar did not wait for it)', settleHeld === true);
await page.unrouteAll({ behavior: 'ignoreErrors' });
check('rescue: and the page never said "Nothing found" for it on the way (it said it was looking for a correction)', !(await page.evaluate(() => window.__said)).some((t) => /Nothing found for “kpttle”/.test(t)) && (await page.evaluate(() => window.__said)).some((t) => /Searching for a correction/.test(t)), (await page.evaluate(() => window.__said)).join(' | '));
check('rescue: and the results of the corrected query', (await page.locator('#results .hit-row').count()) > 0);
check('rescue: and no second sentence for the same thing in the warnings', (await page.locator('#results .warnings').count()) === 0);
check('rescue: and no "did you mean" (the suggestion was taken)', (await page.locator('#results .did-you-mean').count()) === 0);
const insteadLink = bar.locator('a');
check('rescue: the bar names the corrected word, not the expanded query', (await bar.locator('strong').innerText()) === 'kettle', await bar.locator('strong').innerText());
check('a11y: the results region is not a live region; a short status line announces the result instead', (await page.locator('#results[aria-live]').count()) === 0 && (await page.locator('#results').evaluate((el) => el.closest('[aria-live]') === null)) && /kettle/.test(await page.locator('[role=status][data-live-search-target=status]').innerText()) && (await page.locator('[role=status][data-live-search-target=status]').innerText()).length < 120, await page.locator('[role=status][data-live-search-target=status]').textContent());
check('rescue: the link says what it searches, in the typed words', (await insteadLink.innerText()) === 'Search for “kpttle” instead', await insteadLink.innerText());
check('rescue: and it asks for the exact text', ((await insteadLink.getAttribute('href')) ?? '').includes('exact=1'));

// typing on to a query that finds something removes the bar (it belongs to the fragment the live search replaces)
await page.fill('input[name=q]', 'kettle');
await resultsSettled(page, 'q=kettle');
check('rescue: a following search that needs no rescue removes the bar', (await page.locator('#results .corrected').count()) === 0 && (await page.locator('#results .hit-row').count()) > 0);
await page.fill('input[name=q]', 'kpttle');
await page.waitForSelector('#results .corrected', { timeout: 6000 });
check('rescue: typing the typo again brings it back', (await page.locator('#results .corrected').count()) === 1 && (await page.locator('#results .hit-row').count()) > 0);
await page.fill('input[name=q]', 'kettle');
await page.waitForSelector('#results .hit-row');
await page.waitForFunction(() => document.querySelectorAll('#results .corrected').length === 0);
check('rescue: and a search that needs no rescue takes it away again', (await page.locator('#results .corrected').count()) === 0);
// the owner's rule: a word that finds results is never rescued while it is typed, whatever the next letter will make of it
await page.fill('input[name=q]', '');
await page.keyboard.type('wireles mou', { delay: 50 });
await resultsSettled(page, 'q=wireles');
check('rescue: a text that finds results (typo tolerance, a half-typed word) shows no bar while it is typed', (await page.locator('#results .corrected').count()) === 0 && (await page.locator('#results .hit-row').count()) > 0);
// the rescue is not for a text with nothing close: after the request for it, the answer is "Nothing found"
await page.fill('input[name=q]', `qzxv${suffix}7`);
await page.waitForFunction(() => /Nothing found/.test(document.querySelector('#results .empty')?.innerText ?? ''));
check('rescue: a text nothing can rescue ends in "Nothing found", not in "Searching for a correction"', !/Searching for a correction/.test(await page.locator('#results').innerText()));
// Enter is a search the visitor means: a page load, rescued at once
await page.fill('input[name=q]', 'kpttle');
await Promise.all([page.waitForURL(/q=kpttle/), page.keyboard.press('Enter')]);
await idle(page);
check('rescue: Enter shows the bar at once, with the results', (await page.locator('#results .corrected').count()) === 1 && (await page.locator('#results .hit-row').count()) > 0);

// the link, with the keyboard: the focus and Enter
await page.locator('#results .corrected a').focus();
check('rescue: the link takes the keyboard focus', await page.evaluate(() => document.activeElement?.closest('.corrected') !== null));
await Promise.all([page.waitForURL(/exact=1/), page.keyboard.press('Enter')]);
await idle(page);
check('rescue: "search instead" keeps the typed text and adds exact=1', page.url().includes('q=kpttle') && page.url().includes('exact=1'), page.url());
check('rescue: and shows no bar and no results', (await page.locator('.corrected').count()) === 0 && (await page.locator('#results .hit-row').count()) === 0);
check('rescue: but says nothing was found for the typed text, with the suggestion', /Nothing found for “kpttle”/.test(await page.locator('#results .empty').innerText()) && (await page.locator('#results .did-you-mean a').count()) === 1);
check('rescue: the Results and Speed links keep the exact text', ((await page.locator('.segmented a >> text=Speed').getAttribute('href')) ?? '').includes('exact=1'));

// a normal query, a typo that typo tolerance finds, and nonsense: no bar
for (const [what, q, hits] of [['a normal query', 'mouse', true], ['a typo that typo tolerance finds (it has results and a suggestion)', 'hedphones', true], ['nonsense', `qzxv${suffix}8`, false]]) {
    await go(page, `${BASE}/?q=${encodeURIComponent(q)}`);
    check(`rescue: ${what} shows no bar`, (await page.locator('.corrected').count()) === 0 && ((await page.locator('#results .hit-row').count()) > 0) === hits);
}

// nothing found: one block across the whole results area (not in the narrow facet column), no repeated examples, the time as a small stat
await go(page, `${BASE}/?q=qzxv${suffix}6`);
const emptyBox = await page.locator('#results .empty').boundingBox();
const resultsBox = await page.locator('#results .results').boundingBox();
check('nothing found: the message spans the results area', emptyBox !== null && resultsBox !== null && emptyBox.width > resultsBox.width * 0.9, JSON.stringify([emptyBox, resultsBox]));
check('nothing found: no copy of the example chips; the time is shown ("0 products" only as its caption)', (await page.locator('#results .empty .chip').count()) === 0 && /^0 products/.test(await page.locator('#results .stat .stat-caption').innerText()));

// a typo that typo tolerance already found says "Including results for ...", not "Did you mean": the results are the suggestion's
await go(page, `${BASE}/?q=hedphones`);
check('a typo that typo tolerance finds says "Including results for headphones", with no question', /^Including results for\s+headphones$/.test((await page.locator('#results .did-you-mean').innerText()).trim()) && (await page.locator('#results .did-you-mean a').count()) === 0);
check('the headline no longer carries the expanded query; the disclosure does', !(await page.locator('#results .stat-caption').innerText()).includes('understood as') && /understood as/.test(await page.locator('#results .disclosure').textContent()));

// the visitor's own words are escaped, in the bar and in the "nothing found" line: no element comes out of them
const hostile = 'mpuse<>"\'&';
await go(page, `${BASE}/?q=${encodeURIComponent(hostile)}`);
check('rescue: HTML characters in a rescued query are text in the bar', (await page.locator('.corrected a').innerText()) === `Search for “${hostile}” instead` && (await page.locator('.corrected > *').count()) === 2, (await page.locator('.corrected').allInnerTexts()).join('|'));
const injected = '<img src=x onerror="window.__xss=1"> <script>window.__xss=2</script>';
for (const q of [injected, `mpuse ${injected}`]) {
    await go(page, `${BASE}/?q=${encodeURIComponent(q)}`);
    await page.waitForTimeout(300);
    check('rescue: HTML in the typed text is not an element and does not run', (await page.locator('#results img, #results script').count()) === 0 && (await page.evaluate(() => window.__xss)) === undefined && (await page.locator('#results').innerHTML()).includes('&lt;img'));
}

// the log keeps what was typed, with the hits of the rescued search: the typo is among the most searched, not among the searches that found nothing
// (on a used stack "mpuse" may already be in the zero-result table from a deliberate exact=1 search: what must not change is its count there)
const zeroCountOf = async (word) => {
    await go(page, BASE + '/under-the-hood/analytics');
    const rows = await page.locator('.table-card').nth(1).locator('tbody tr').all();
    for (const tr of rows) {
        if ((await tr.locator('td code').first().innerText()).trim() === word) {
            return Number((await tr.locator('td').nth(1).innerText()).replace(/\D/g, ''));
        }
    }
    return 0;
};
const zeroBefore = await zeroCountOf('mpuse');
for (let i = 0; i < 3; i++) {
    await go(page, BASE + '/?q=mpuse');
}
let rescuedTop = [];
let rescuedZero = [];
let rescuedRows = [];
for (let attempt = 0; attempt < 6; attempt++) {
    await go(page, BASE + '/under-the-hood/analytics');
    const tables = page.locator('.table-card');
    rescuedTop = (await tables.nth(0).locator('td code').allTextContents()).map((t) => t.trim());
    rescuedZero = (await tables.nth(1).locator('td code').allTextContents()).map((t) => t.trim());
    rescuedRows = await listSection.locator('tbody tr').all();
    if (rescuedTop.includes('mpuse')) {
        break;
    }
    await page.waitForTimeout(500);
}
if (!rescuedTop.includes('mpuse')) {
    rescuedTop = await outrank(page, 'mpuse', 0);
    await go(page, BASE + '/under-the-hood/analytics');
    rescuedZero = (await page.locator('.table-card').nth(1).locator('td code').allTextContents()).map((t) => t.trim());
    rescuedRows = await listSection.locator('tbody tr').all();
}
check('rescue: the analytics page lists the rescued typo among the most searched', rescuedTop.includes('mpuse'), rescuedTop.join(', '));
const zeroAfter = await zeroCountOf('mpuse');
await go(page, BASE + '/under-the-hood/analytics');
rescuedRows = await listSection.locator('tbody tr').all();
check('rescue: and not among the searches that found nothing (its count there did not grow)', zeroAfter === zeroBefore, `${zeroBefore} -> ${zeroAfter}`);
const rescuedHits = [];
const insteadHits = [];
for (const tr of rescuedRows) {
    const typed = await tr.locator('td code').innerText();
    if (typed === 'mpuse') {
        rescuedHits.push((await tr.locator('td.num').innerText()).trim());
    } else if (typed === 'kpttle') {
        insteadHits.push((await tr.locator('td.num').innerText()).trim());
    }
}
check('rescue: the same text searched "instead" (exact) is logged as the search that found nothing it is, next to the rescued one', insteadHits.includes('0') && insteadHits.some((h) => h !== '0'), insteadHits.join(', '));
check('rescue: who searched what lists the typed text with the hits of the rescued search', rescuedHits.length > 0 && rescuedHits.every((h) => h !== '0'), rescuedHits.join(', '));
await go(page, BASE + '/under-the-hood/observability?q=mpuse');
check('rescue: the observability page counts a rescued search', /fuzzphony\.search\.rescued/.test(await page.locator('body').innerText()));
await go(page, BASE + '/relevance?q=kpttle'); // (not logged: the page runs searches of its own)
check('rescue: the Relevance page shows what each rule finds, not a rescue (the price of a letter replaced in the middle)', /\b0 hits/.test(await page.locator('body').innerText()));
// the Relevance and Synonyms pages run searches of their own (forced typo tolerance, a flat similarity, a suggestion): none is logged
const relWord = `relw${suffix}`;
for (const path of ['/relevance?q=', '/under-the-hood/synonyms?q=']) {
    for (let i = 0; i < 3; i++) {
        await go(page, BASE + path + relWord);
    }
}
await page.waitForTimeout(1500);
check('the Relevance and Synonyms pages log nothing', !(await listRows('')).some((r) => r[4] === relWord));

// a search the visitor means is logged once, with the hits it found: the probe that decided what to answer is not a row of its own, and the
// run that logs a found search happens after the response (kernel.terminate), so the row may come a moment later
const onceWord = `mouse${[...suffix].reverse().join('')}`;
await go(page, `${BASE}/?q=${onceWord}`);
let onceRows = [];
for (let attempt = 0; attempt < 8 && onceRows.length === 0; attempt++) {
    await page.waitForTimeout(500);
    onceRows = rowOf(await listRows(''), onceWord);
}
await page.waitForTimeout(1500);
onceRows = rowOf(await listRows(''), onceWord);
check('a search that found something is logged once, with its hits', onceRows.length === 1 && onceRows[0][5] !== '0', onceRows.map((r) => r.join(' | ')).join(' / '));

// a total at the candidate cap is "2,000+", not "2,000.0" (the table of the most searched) or a bare 2,000 (the list)
await go(page, `${BASE}/?q=office`); // "office" matches about a third of the catalogue (the usage "the office" and the category Office), so it is capped from about 6,000 rows up
await page.waitForTimeout(2000);
await go(page, `${BASE}/under-the-hood/analytics`);
const analyticsText = await page.locator('main').innerText();
// the cap is only reachable when a search matches 2,000 or more rows: read the average hits of the "office" row; a smaller stack cannot show the case
const officeAvg = await page.locator('main tr').evaluateAll((trs) => {
    const tr = trs.find((r) => /^\s*office\b/i.test(r.innerText));
    const cells = tr ? [...tr.querySelectorAll('td.num')].map((c) => parseFloat(c.innerText.replace(/,/g, ''))).filter((n) => !Number.isNaN(n)) : [];
    return cells.length ? Math.max(...cells) : null;
});
if (officeAvg !== null && officeAvg < 2000 && !/2,000/.test(analyticsText)) skip('analytics: a capped total is shown as 2,000+', `"office" matches only ${officeAvg} rows on this data size (the cap is 2,000)`);
else check('analytics: a capped total is shown as 2,000+',/2,000\+/.test(analyticsText) && !/2,000\.0|2,000(?!\+)/.test(analyticsText), (analyticsText.match(/.{20}2,000.{10}/g) ?? []).join(' / '));

// small things the accessibility check found
await go(page, `${BASE}/relevance?q=tv`);
const h2s = (await page.locator('main h2').allTextContents()).map((t) => t.trim());
check('relevance: no two headings of level 2 have the same text', new Set(h2s).size === h2s.length, h2s.join(' | '));
await go(page, `${BASE}/tune?q=mouse`);
check('tune: the sliders are 24 px tall at least and the view switch has no frame of its own', (await page.locator('input[type=range]').evaluateAll((els) => els.every((e) => e.getBoundingClientRect().height >= 24))) && (await page.locator('fieldset.segmented').evaluate((f) => getComputedStyle(f).borderTopWidth)) === '0px');
// benchmark: a non-zero hit count is green (success colour), a 0 is red (danger colour), in both hits columns
await go(page, `${BASE}/under-the-hood/benchmark`);
await page.waitForFunction(() => { const r = [...document.querySelectorAll('tbody tr')]; return r.length > 0 && r.every((t) => t.children.length === 7 && /^\d+/.test(t.children[6].textContent.trim())); }, null, { timeout: 180000 }).catch(() => {});
const hitCols = await page.evaluate(() => {
    const ok = document.createElement('span'); ok.className = 's-ok'; document.body.append(ok);
    const bad = document.createElement('span'); bad.className = 's-error'; document.body.append(bad);
    const okC = getComputedStyle(ok).color, badC = getComputedStyle(bad).color; ok.remove(); bad.remove();
    const cells = [...document.querySelectorAll('tbody tr')].flatMap((tr) => [tr.children[3], tr.children[6]]).filter(Boolean);
    return { n: cells.length, bad: cells.filter((c) => { const v = parseInt(c.textContent, 10); return getComputedStyle(c).color !== (v > 0 ? okC : badC); }).length, pos: cells.filter((c) => parseInt(c.textContent, 10) > 0).length };
});
check('benchmark: a non-zero hits cell has the success colour and a 0 the danger colour (both hits columns)', hitCols.n >= 2 && hitCols.pos > 0 && hitCols.bad === 0, JSON.stringify(hitCols));
// tune: "Start from" label, icon and the three chips share one line on narrow phones
for (const w of [320, 360, 390, 420]) {
    const ctx = await browser.newContext({ bypassCSP, viewport: { width: w, height: 800 }, reducedMotion: 'reduce' });
    const pg = await ctx.newPage();
    await go(pg, `${BASE}/tune?q=mouse`);
    const r = await pg.evaluate(() => {
        const els = [...document.querySelectorAll('.profile-label, .profile-set .chip, .profile-label .tip-btn')];
        const tops = new Set(els.map((e) => Math.round(e.getBoundingClientRect().top + e.getBoundingClientRect().height / 2)));
        const chips = [...document.querySelectorAll('.profile-set .chip')].map((e) => e.getBoundingClientRect());
        return { lines: tops.size, minH: Math.min(...chips.map((c) => c.height)), minW: Math.min(...chips.map((c) => c.width)), scroll: document.documentElement.scrollWidth > innerWidth };
    });
    check(`tune: Start from, its icon and the chips share one line at ${w} px, targets >= 24 px, no sideways scroll`, r.lines === 1 && r.minH >= 24 && r.minW >= 24 && !r.scroll, JSON.stringify(r));
    await ctx.close();
}
await go(page, `${BASE}/under-the-hood/doctor`);
check('doctor: a skipped check does not wear the disclosure chevron', (await page.locator('.status-dot use[href="#i-chevron"]').count()) === 0);
await go(p2, `${BASE}/under-the-hood/analytics`);
check('analytics on a phone: a table that scrolls sideways can be reached with the keyboard and has a name', await p2.locator('.table-card').evaluateAll((els) => els.every((e) => e.scrollWidth <= e.clientWidth || (e.tabIndex === 0 && e.getAttribute('role') === 'region' && e.hasAttribute('aria-label')))));

// microcopy
await go(page, BASE + '/');
check('home: one line says what Fuzzphony is, with links to the repository and the documentation', (await page.locator('.hero .about a[href*="github.com/er2es/fuzzphony"]').count()) === 2 && /PostgreSQL/.test(await page.locator('.hero .about').innerText()));
await go(page, `${BASE}/under-the-hood/observability`);
const observed = await page.locator('main').innerText();
check('observability: milliseconds with one decimal and counts in plain words', /[\d,]+\.\d ms/.test(observed) && !/\d\.\d{3} ms/.test(observed) && !/item\(s\)/.test(observed), observed.slice(0, 400));
await go(page, `${BASE}/languages?lang=en&q=telly`);
check('languages: the merged list shows ranks, not scores of different indexes', (await page.locator('section[aria-labelledby=all] .row-trailing').first().innerText()).trim() === '#1' && /found through its synonyms/.test(await page.locator('aside[aria-labelledby=analysis]').innerText()));

// 0.9.10: a language switch drops the old query: the chips link to ?lang=xx only, the box is empty and that language's examples show
await go(page, `${BASE}/languages?lang=es&q=canciones`);
check('languages: the chips do not carry the query', (await page.locator('nav[aria-label=Language] a').evaluateAll((as) => as.every((a) => !a.getAttribute('href').includes('q=')))));
await page.locator('nav[aria-label=Language] a[lang=hu]').click();
await page.waitForURL(/lang=hu/);
check('languages: switching the language empties the box, drops q from the address and shows the examples of that language',
    !page.url().includes('q=') && (await page.inputValue('input[type=search]')) === '' && /Try, in Hungarian/.test(await page.locator('main').innerText()) && (await page.locator('#contrast').count()) === 0, page.url());
await go(page, `${BASE}/languages?lang=ja&q=ﾏｳｽ`);
check('languages: a Japanese search sets lang=ja on the box and the hits, and folds half-width kana', (await page.locator('input[type=search]').getAttribute('lang')) === 'ja' && (await page.locator('.hit-row .row-title').first().getAttribute('lang')) === 'ja' && (await page.locator('.hit-row').count()) > 0);
await go(page, `${BASE}/languages?lang=hu&q=zene`);
check('languages: ?lang=xx&q=... typed or linked directly still searches', (await page.inputValue('input[type=search]')) === 'zene' && (await page.locator('#contrast').count()) === 1);

// 1.2: Japanese, Chinese and Korean (the experimental cjk analyzer): each language finds its words, with highlight, in the unspaced forms,
// the kana / width variants and the mixed Latin text; the chips, the analysis (two-character tokens), the suggest dropdown and the synonyms work
const cjkHits = async (lang, q) => {
    await go(page, `${BASE}/languages?lang=${lang}&q=${encodeURIComponent(q)}`);
    const rows = await page.locator('section[aria-labelledby=hits] .hit-row').allInnerTexts();
    return { rows, marks: await page.locator('section[aria-labelledby=hits] .hit-row mark').count(), text: await page.locator('main').innerText() };
};
for (const [lang, q, expect, what] of [
    ['ja', 'コードレスドリル', 'コードレスドリル 18V', 'an unspaced word'],
    ['ja', 'ドリル', 'ハンマードリル', 'a word inside an unspaced run'],
    ['ja', 'こーひーめーかー', 'コーヒーメーカー', 'hiragana for katakana'],
    ['ja', 'ﾏｳｽ', 'ワイヤレスマウス', 'half-width katakana'],
    ['ja', 'ＬＥＤデスクライト', 'LEDデスクライト', 'full-width Latin'],
    ['ja', 'USB ハブ', 'USBハブ', 'Latin and Japanese mixed'],
    ['ja', 'ヘッドフォン', 'ワイヤレスヘッドホン', 'a synonym (spelling variant)'],
    ['ja', 'コーヒメーカー', 'コーヒーメーカー', 'a typo'],
    ['zh', '无线鼠标', '无线鼠标', 'an unspaced word'],
    ['zh', '电钻', '无线电钻', 'a word inside an unspaced run'],
    ['zh', 'USB 集线器', 'USB集线器', 'Latin and Chinese mixed'],
    ['zh', 'ＬＥＤ台灯', 'LED台灯', 'full-width Latin'],
    ['zh', '滑鼠', '无线鼠标', 'a synonym (traditional script)'],
    ['zh', '蓝牙音响', '蓝牙音箱', 'a typo'],
    ['ko', '무선 마우스', '무선 마우스', 'words'],
    ['ko', '마우', '게이밍 마우스', 'part of a word'],
    ['ko', 'USB 허브', 'USB 허브', 'Latin and Korean mixed'],
    ['ko', '헤드셋', '무선 헤드폰', 'a synonym'],
    ['ko', '블루투즈 스피커', '블루투스 스피커', 'a typo'],
    ['ko', '무선마우스', '무선 마우스', 'no space (typo tolerance)'],
]) {
    const r = await cjkHits(lang, q);
    check(`languages ${lang}: ${what} (${q}) finds ${expect}, highlighted`, r.rows.some((t) => t.includes(expect)) && r.marks > 0, r.rows.slice(0, 2).join(' | '));
}
await go(page, `${BASE}/languages?lang=ja&q=${encodeURIComponent('ﾏｳｽ')}`);
const jaAnalysis = await page.locator('aside[aria-labelledby=analysis]').innerText();
check('languages ja: the analysis shows the folded word and its two-character tokens, the analyzer instead of a text search configuration', /マウス/.test(jaAnalysis) && /ウス/.test(jaAnalysis) && /Analyzer: cjk/.test(await page.locator('main').innerText()) && !/stop word/.test(jaAnalysis), jaAnalysis.slice(0, 200));
await go(page, `${BASE}/languages?lang=ko`);
check('languages: the three CJK languages have chips and example rows (no spaces, kana or width variant, mixed Latin)', (await page.locator('nav[aria-label=Language] a[lang=ja]').innerText()).includes('日本語') && (await page.locator('nav[aria-label=Language] a[lang=zh]').count()) === 1 && (await page.locator('.preset-link').count()) >= 6 && /Latin and Korean/.test(await page.locator('main').innerText()));
await go(page, `${BASE}/languages?lang=ja`);
check('languages ja: example rows cover unspaced, hiragana, half-width, full-width, mixed and synonym', (await (async () => { const f = (await page.locator('main .flag').allInnerTexts()).join('|'); return ['no spaces', 'hiragana', 'half-width kana', 'full-width', 'Latin and Japanese', 'synonym'].every((k) => f.includes(k)); })()) && (await page.locator('.preset-link').count()) >= 7);
await go(page, `${BASE}/languages?lang=zh&q=${encodeURIComponent('无线')}`);
check('languages: the merged list of all languages includes the CJK ones', (await page.locator('section[aria-labelledby=all] .lang-flag').allInnerTexts()).some((t) => ['ja', 'zh', 'ko'].includes(t.trim().toLowerCase())) && /all 8 languages at once/i.test(await page.locator('main').innerText()));
for (const [index, q, expect] of [['lang_ja', 'ワイヤ', 'ワイヤレスマウス'], ['lang_zh', '无线', '无线鼠标'], ['lang_ko', '마우', '마우스']]) {
    const j = await (await page.request.get(`${BASE}/suggest?index=${index}&q=${encodeURIComponent(q)}`)).json();
    check(`suggest ${index}: completions and products for ${q}`, j.completions.includes(expect) || j.products.some((p) => p.name.includes(expect)), JSON.stringify(j).slice(0, 200));
}
await go(page, `${BASE}/under-the-hood/synonyms?index=lang_ja&q=${encodeURIComponent('PC')}`);
check('synonyms: the Japanese list is editable and a synonym (PC = パソコン) finds the products', (await page.locator('textarea[name=body]').inputValue()).includes('ヘッドホン') && (await page.locator('main .hit-row, main .row-title').count()) > 0);
await go(page, `${BASE}/under-the-hood/doctor?index=lang_ja`);
const jaDoctor = await page.locator('main').innerText();
check('doctor lang_ja: the cjk analyzer adds the CJK fold checks, ext-intl is loaded in the demo image', /CJK fold function/.test(jaDoctor) && /CJK fold \(PHP\)/.test(jaDoctor) && /ext-intl is loaded/.test(jaDoctor), jaDoctor.slice(0, 300));
await go(page, `${BASE}/under-the-hood/doctor?index=lang_zh`);
check('doctor: the index chips list the catalogue and the three cjk indexes', (await page.locator('nav[aria-label=Index] a').count()) === 4 && (await page.locator('nav[aria-label=Index] a[aria-current=page]').innerText()).includes('lang_zh'));
await go(page, `${BASE}/under-the-hood/observability?index=lang_ko&q=${encodeURIComponent('마우')}`);
check('observability lang_ko: the metrics of a Korean search', /fuzzphony\.search\.took_ms/.test(await page.locator('main').innerText()) && (await page.locator('nav[aria-label=Index] a[aria-current=page]').innerText()).includes('lang_ko'));
await go(page, `${BASE}/under-the-hood/wizard?sample=cjk`);
const cjkWizard = await page.locator('main').textContent(); // the exports sit in closed disclosures
check('wizard: the Japanese (cjk) sample exports analyzer: cjk and language: simple as YAML, builder and attributes', /analyzer: cjk/.test(cjkWizard) && /analyzer: 'cjk'/.test(cjkWizard) && /language: simple/.test(cjkWizard) && /The Japanese sample is loaded/.test(cjkWizard), cjkWizard.slice(0, 300));
check('doctor, observability and wizard: unknown cjk index is a 404', (await page.request.get(`${BASE}/under-the-hood/doctor?index=nope`)).status() === 404 && (await page.request.get(`${BASE}/under-the-hood/observability?index=nope`)).status() === 404);

// 0.9.10: emptying the box takes q out of the address on every page with a search box (a reload shows the empty page, other parameters stay)
await go(page, BASE + '/');
await page.click('input[type=search]');
await page.keyboard.type('mouse', { delay: 40 });
await page.waitForFunction(() => location.search.includes('q=mouse'));
await page.click('.search-field .clear');
await page.waitForFunction(() => !location.search.includes('q='));
await go(page, page.url());
check('home: clearing the box removes q from the address, a reload shows the empty page', !page.url().includes('q=') && (await page.inputValue('input[type=search]')) === '' && (await page.locator('#results .hit-row').count()) === 0, page.url());
await go(page, BASE + '/?q=mouse&category=Computers');
await page.fill('input[type=search]', '');
await page.waitForFunction(() => !location.search.includes('q='));
check('home: and the filters stay in the address', page.url().includes('category=Computers'), page.url());
for (const [path, keep] of [['/relevance?q=mouse', null], ['/languages?lang=fr&q=chevaux', 'lang=fr'], ['/under-the-hood/synonyms?q=tv', null], ['/under-the-hood/security?as=anonymous&q=salary', 'as=anonymous']]) {
    await go(page, BASE + path);
    await page.fill('input[type=search]', '');
    await page.waitForFunction(() => !new URLSearchParams(location.search).has('q'));
    await idle(page);
    check(`${path.split('?')[0]}: clearing the box removes q from the address${keep ? ' and keeps ' + keep : ''}`, !page.url().includes('q=') && (keep === null || page.url().includes(keep)) && (await page.inputValue('input[type=search]')) === '', page.url());
}
// observability always measures something: without q it is the default example, so the box refills but the address has no q
await go(page, `${BASE}/under-the-hood/observability?q=mouse`);
await page.fill('input[type=search]', '');
await page.waitForFunction(() => !location.search.includes('q='));
check('observability: clearing the box removes q from the address (the page falls back to its default example)', !page.url().includes('q='), page.url());
await go(page, `${BASE}/tune?q=mouse`);
await page.fill('input[type=search]', '');
await page.waitForFunction(() => new URLSearchParams(location.search).get('q') === '');
await go(page, page.url());
check('tune: clearing the box empties the address parameter too, and a reload keeps the empty search', (await page.inputValue('input[type=search]')) === '' && !page.url().includes('mouse'), page.url());

// 0.9.10: the footer sits at the bottom of the window on a short page and below the content on a tall one (never fixed or sticky)
const footerBox = () => page.evaluate(() => {
    const f = document.querySelector('footer.site-footer');
    const r = f.getBoundingClientRect();
    return { bottom: r.bottom + scrollY, top: r.top + scrollY, vh: innerHeight, doc: document.documentElement.scrollHeight, mainBottom: document.querySelector('main').getBoundingClientRect().bottom + scrollY, position: getComputedStyle(f).position };
});
for (const path of ['/', '/nope']) {
    await go(page, BASE + path);
    const box = await footerBox();
    check(`footer: ${path === '/' ? 'the empty home page' : 'the error page'} ends with the footer exactly at the bottom of the window`, Math.abs(box.bottom - box.vh) < 1 && box.doc <= box.vh && box.position === 'static', JSON.stringify(box));
}
await go(page, BASE + '/?q=mouse');
await page.waitForSelector('#results .hit-row');
const tall = await footerBox();
check('footer: a tall results page has it below the content, at the end of the document', tall.doc > tall.vh && Math.abs(tall.bottom - tall.doc) < 1 && tall.top >= tall.mainBottom - 1 && tall.position === 'static', JSON.stringify(tall));
const foot = await page.locator('footer.site-footer').evaluate((f) => ({ text: f.innerText, links: [...f.querySelectorAll('a')].map((a) => [a.innerText.trim(), a.href]), role: f.parentElement.tagName }));
check('footer: a landmark child of <body> with the Fuzzphony version (a release number, not dev-main)', foot.role === 'BODY' && /^Fuzzphony\s+\d+\.\d+\.\d+/.test(foot.text.trim()) && !/dev-/.test(foot.text), foot.text);
check('footer: links to the documentation, GitHub, the changelog and the licence', ['Documentation', 'GitHub', 'Changelog', 'MIT licence'].every((n) => foot.links.some(([t, h]) => t === n && h.startsWith('https://github.com/er2es/fuzzphony'))), JSON.stringify(foot.links));
{
    const phone = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
    const pp = await phone.newPage();
    await go(pp, BASE + '/');
    const m = await pp.evaluate(() => ({ bottom: document.querySelector('footer.site-footer').getBoundingClientRect().bottom, vh: innerHeight, tab: document.querySelector('.nav').getBoundingClientRect().top, foot: document.querySelector('.footer-links').getBoundingClientRect().bottom }));
    check('footer: on a phone it still ends at the bottom of the window, and its links are above the tab bar', m.bottom >= m.vh - 1 && m.foot <= m.tab, JSON.stringify(m));
    // the brand and the links are centred on the page at every width
    for (const width of [1280, 900, 700, 390]) {
        await pp.setViewportSize({ width, height: 844 });
        const c = await pp.evaluate(() => {
            const wm = document.querySelector('.wordmark').getBoundingClientRect();
            const nav = document.querySelector('.nav').getBoundingClientRect();
            return { navCentre: (nav.left + nav.right) / 2, wmCentre: (wm.left + wm.right) / 2, vw: document.documentElement.clientWidth, over: document.documentElement.scrollWidth - document.documentElement.clientWidth, wmRight: wm.right, navLeft: nav.left, stacked: nav.top > wm.bottom - 1 };
        });
        const fixedNav = width <= 640; // a tab bar at the bottom: centred too, the brand centred above
        check(`menu: centred on the page at ${width} px, no overflow`, Math.abs(c.navCentre - c.vw / 2) < (width >= 960 ? 48 : 2) && c.over <= 0 && (width >= 960 ? c.wmRight <= c.navLeft : Math.abs(c.wmCentre - c.vw / 2) < 2), JSON.stringify(c) + String(fixedNav));
    }
    await phone.close();
}

// 0.9.10: the Relevance page says why each row was found; the Flat 0.3 column's brand-only rows name the brand and the similarity, and the brand is marked
await go(page, `${BASE}/relevance?q=tv`);
const flatColumn = page.locator('.two-up > div').nth(1);
const flatRows = await flatColumn.locator('.hit-row').evaluateAll((rows) => rows.map((r) => ({ why: r.querySelector('.row-why')?.innerText ?? '', marked: [...r.querySelectorAll('.row-sub mark')].map((m) => m.textContent), only: r.querySelector('.flag')?.textContent ?? '' })));
check('relevance: every row has a Why text, as real text', flatRows.length > 0 && (await page.locator('.two-up .hit-row').evaluateAll((rows) => rows.every((r) => /^Why:\s+\S/.test(r.querySelector('.row-why')?.innerText ?? '')))), JSON.stringify(flatRows.slice(0, 2)));
// "tv" has only the three televisions as exact matches (the demo additions), and typo tolerance is forced on, so the rest of the Flat 0.3 top eight are brand-only typo rows of any brand ("tefal" on the seed), which the by-length column does not have: on every data size
check('relevance: the "only here" rows of Flat 0.3 say they matched in the brand by typo tolerance (a brand ~ tv, a similarity and one shared trigram) and the brand is marked',
    flatRows.some((r) => r.only === 'only here' && (/brand by typo tolerance: “([^”]+)” ~ “tv”, similarity 0\.\d\d \(they share one trigram\)/i.exec(r.why)?.[1] ?? '').toLowerCase() === r.marked.join().toLowerCase() && r.marked.length > 0), JSON.stringify(flatRows.slice(0, 8)));
check('relevance: a row found by the word says so, and a synonym row says synonym', /Matched in name \(“tv”\): the word itself/.test(await page.locator('.two-up .row-why').first().innerText()) && /synonym/.test(await page.locator('.two-up').innerText()));
check('relevance: the caption explains the flat threshold', /single shared trigram/.test(await page.locator('#typos').locator('xpath=..').innerText()));

// 0.9.10: the colour scheme switch (System / Light / Dark): the choice lasts, is applied before the first paint, and System follows the device
{
    const lightBg = 'rgb(245, 245, 247)';
    const darkBg = 'rgb(0, 0, 0)';
    const bg = (pg) => pg.evaluate(() => getComputedStyle(document.body).backgroundColor);
    const sw = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, colorScheme: 'light', reducedMotion: 'reduce' });
    const tp = await sw.newPage();
    tp.setDefaultTimeout(8000);
    await go(tp, BASE + '/relevance');
    check('theme: a group with three buttons named System, Light and Dark, System pressed first', JSON.stringify(await tp.locator('.theme-switch').evaluate((g) => [g.getAttribute('role'), g.getAttribute('aria-label'), ...[...g.querySelectorAll('button')].map((b) => `${b.getAttribute('aria-label')}:${b.getAttribute('aria-pressed')}`)])) === JSON.stringify(['group', 'Colour scheme', 'System:true', 'Light:false', 'Dark:false']));
    check('theme: System follows the device (light here)', (await bg(tp)) === lightBg && (await tp.evaluate(() => document.documentElement.dataset.theme)) === undefined);
    await tp.emulateMedia({ colorScheme: 'dark' });
    check('theme: and when the device changes to dark', (await bg(tp)) === darkBg);
    await tp.emulateMedia({ colorScheme: 'light' });
    await tp.locator('.theme-switch button[aria-label=Dark]').click();
    check('theme: Dark wins over a light device, is pressed and stored', (await bg(tp)) === darkBg && (await tp.locator('.theme-switch button[aria-label=Dark]').getAttribute('aria-pressed')) === 'true' && (await tp.evaluate(() => localStorage.getItem('fuzzphony-theme'))) === 'dark');
    await tp.addInitScript(() => document.addEventListener('DOMContentLoaded', () => { window.__themeAtDcl = document.documentElement.dataset.theme; }));
    await go(tp, BASE + '/');
    check('theme: a reload keeps it, and the attribute is there before the document has loaded (no flash)', (await bg(tp)) === darkBg && (await tp.evaluate(() => window.__themeAtDcl)) === 'dark' && (await tp.locator('.theme-switch button[aria-label=Dark]').getAttribute('aria-pressed')) === 'true');
    await tp.locator('.theme-switch button[aria-label=Light]').focus();
    await tp.keyboard.press('Enter');
    check('theme: the buttons work with the keyboard (Light)', (await bg(tp)) === lightBg && (await tp.evaluate(() => localStorage.getItem('fuzzphony-theme'))) === 'light');
    check('theme: a focused button has a visible focus ring', await tp.locator('.theme-switch button[aria-label=Light]').evaluate((b) => { const s = getComputedStyle(b); return s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) >= 2; }));
    await tp.locator('.theme-switch button[aria-label=System]').click();
    check('theme: System forgets the choice and follows the device again', (await tp.evaluate(() => localStorage.getItem('fuzzphony-theme'))) === null && (await tp.evaluate(() => document.documentElement.dataset.theme)) === undefined && (await bg(tp)) === lightBg);
    await tp.evaluate(() => Storage.prototype.getItem = () => { throw new Error('blocked'); });
    await tp.locator('.theme-switch button[aria-label=Dark]').click();
    check('theme: storage that throws does not break the switch (it holds for this page view)', (await bg(tp)) === darkBg);
    await sw.close();
    const ph = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 844 }, colorScheme: 'light', reducedMotion: 'reduce' });
    const pq = await ph.newPage();
    await go(pq, BASE + '/');
    const btn = pq.locator('.theme-switch button[aria-label=Dark]');
    const box = await btn.boundingBox();
    check('theme: on a phone the switch is in the bar, inside the window, with targets of 24 px at least', box !== null && box.x >= 0 && box.x + box.width <= 390 && box.width >= 24 && box.height >= 24, JSON.stringify(box));
    await btn.click();
    check('theme: and works there', (await bg(pq)) === darkBg);
    await ph.close();
}

// the info tooltips of the Tune controls: a button for every control, a custom tooltip that opens on hover, focus and tap, closes on Escape, stays inside a phone
{
    const errors = [];
    const tipCtx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
    const tp = await tipCtx.newPage();
    tp.on('pageerror', (e) => errors.push(e.message));
    tp.on('console', (m) => m.type() === 'error' && !m.text().includes('Cross-Origin-Opener-Policy') && errors.push(m.text()));
    await go(tp, `${BASE}/tune?q=mouse`);
    await tp.waitForSelector('.hit-row');
    const btn = (name) => tp.locator(`.tip-btn[aria-label="What does ${name} do?"]`);
    const shown = () => tp.locator('.tip-bubble:not([hidden])');

    const controls = await tp.evaluate(() => [...document.querySelectorAll('.settings .slider, .settings .setting, .settings .profile-chips')].map((c) => ({
        hasButton: c.querySelector('button.tip-btn') !== null,
        described: (() => { const b = c.querySelector('button.tip-btn'); const t = b && document.getElementById(b.getAttribute('aria-describedby') ?? ''); return t?.getAttribute('role') === 'tooltip' && t.textContent.trim().length > 20; })(),
        named: /^What does .+ do\?$/.test(c.querySelector('button.tip-btn')?.getAttribute('aria-label') ?? ''),
    })));
    check('tune tooltips: every control (at least 16) has an info button that names its setting and points at a tooltip', controls.length >= 16 && controls.every((c) => c.hasButton && c.described && c.named), JSON.stringify(controls.filter((c) => !(c.hasButton && c.described && c.named))));
    check('tune tooltips: the buttons are real <button type=button> of 24 px at least, closed at first', await tp.evaluate(() => [...document.querySelectorAll('.tip-btn')].every((b) => { const r = b.getBoundingClientRect(); return b.type === 'button' && r.width >= 24 && r.height >= 24 && b.getAttribute('aria-expanded') === 'false'; })));
    check('tune tooltips: the icon is an inline sprite drawing, not an icon font', (await tp.locator('.tip-btn svg use[href="#i-info"]').count()) === controls.length);

    // keyboard: focus opens, Enter keeps it and a second Enter closes, Space opens, Escape closes and the focus stays on the button
    await btn('Exact title bonus').focus();
    check('tune tooltips: focus opens the tooltip with its meaning and example', (await shown().count()) === 1 && (await btn('Exact title bonus').getAttribute('aria-expanded')) === 'true' && /whole title equals the query/.test(await shown().innerText()) && /Projector Screen 100 inch/.test(await shown().innerText()));
    await tp.keyboard.press('Enter');
    check('tune tooltips: Enter keeps it open', (await shown().count()) === 1);
    await tp.keyboard.press('Enter');
    check('tune tooltips: and a second Enter closes it', (await shown().count()) === 0 && (await btn('Exact title bonus').getAttribute('aria-expanded')) === 'false');
    await tp.keyboard.press('Space');
    check('tune tooltips: Space opens it', (await shown().count()) === 1);
    await tp.keyboard.press('Escape');
    check('tune tooltips: Escape closes it and the focus stays on the button', (await shown().count()) === 0 && (await tp.evaluate(() => document.activeElement?.getAttribute('aria-label'))) === 'What does Exact title bonus do?' && (await btn('Exact title bonus').getAttribute('aria-expanded')) === 'false');
    await btn('Exact title bonus').blur();

    // pointer: hover opens, only one at a time, leaving closes (unless the button has the focus), a press outside closes
    await btn('Prefix bonus').hover();
    check('tune tooltips: hover opens the tooltip', (await shown().count()) === 1 && /starts with what you typed/.test(await shown().innerText()));
    await btn('Recency half-life (days)').focus();
    check('tune tooltips: only one is open at a time', (await shown().count()) === 1 && /halved/.test(await shown().innerText()));
    await tp.mouse.move(700, 400);
    await tp.waitForTimeout(300);
    check('tune tooltips: the pointer leaving does not close the one the keyboard focus is on', (await shown().count()) === 1);
    await tp.mouse.click(700, 300);
    check('tune tooltips: a press outside closes it', (await shown().count()) === 0);
    await btn('Min relevance').click();
    await tp.mouse.move(700, 400);
    await tp.waitForTimeout(300);
    check('tune tooltips: a click keeps it open until the next click', (await shown().count()) === 1);
    await btn('Min relevance').click();
    check('tune tooltips: and the next click closes it', (await shown().count()) === 0);

    // a re-render of the Live Component (a slider moves) leaves an open tooltip whole; Escape still closes it; no error
    const valueOf = (name) => tp.evaluate((l) => [...document.querySelectorAll('.slider')].find((s) => s.innerText.trim().startsWith(l))?.querySelector('input').value, name);
    await btn('Fuzzy weight').click();
    const requests = [];
    tp.on('request', (r) => r.url().includes('/_components/') && requests.push(r.url()));
    await tp.evaluate(() => { const s = document.querySelector('#in-text'); s.value = '1.55'; s.dispatchEvent(new Event('input', { bubbles: true })); });
    await tp.waitForTimeout(1800);
    check('tune tooltips: a slider that moves re-renders the page and the value is kept', requests.length > 0 && (await valueOf('Full-text weight')) === '1.55', requests.length + ' requests');
    check('tune tooltips: the open tooltip is still whole afterwards', (await shown().count()) === 1 && (await btn('Fuzzy weight').getAttribute('aria-expanded')) === 'true');
    await tp.keyboard.press('Escape');
    check('tune tooltips: Escape still closes it after the re-render', (await shown().count()) === 0);
    // dragging the handle with the mouse: the press closes an open tooltip, nothing stays stuck
    await btn('Candidate limit').click();
    await tp.locator('#in-boost').scrollIntoViewIfNeeded();
    const handle = await tp.locator('#in-boost').boundingBox();
    await tp.mouse.move(handle.x + 10, handle.y + handle.height / 2);
    await tp.mouse.down();
    await tp.mouse.move(handle.x + handle.width / 2, handle.y + handle.height / 2, { steps: 5 });
    await tp.mouse.up();
    await tp.waitForTimeout(1800);
    check('tune tooltips: dragging a slider closes the tooltip, the readout follows and the page has no error', (await shown().count()) === 0 && parseFloat(await valueOf('Popularity boost')) > 0 && errors.length === 0, errors.join(' | '));
    await btn('Candidate limit').focus();
    check('tune tooltips: the buttons still work after the slider re-rendered the page', (await shown().count()) === 1);
    await tipCtx.close();

    // readable in both schemes: the text of the bubble against its background, 4.5:1 at least
    const contrast = (rgbs) => {
        const lum = (c) => {
            const [r, g, b] = c.match(/[\d.]+/g).slice(0, 3).map(Number).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; });
            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const [a, b] = rgbs.map(lum);
        return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    };
    for (const scheme of ['light', 'dark']) {
        const c = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, colorScheme: scheme, reducedMotion: 'reduce' });
        const sp = await c.newPage();
        await go(sp, `${BASE}/tune?q=mouse`);
        await sp.locator('.tip-btn').first().focus();
        const colours = await sp.locator('.tip-bubble:not([hidden])').evaluate((e) => [getComputedStyle(e).color, getComputedStyle(e).backgroundColor]);
        const ratio = contrast(colours);
        check(`tune tooltips: the text is readable in the ${scheme} scheme (${ratio.toFixed(1)}:1)`, ratio >= 4.5, colours.join(' on '));
        await c.close();
    }

    // a phone: every tooltip opens by tap inside the window, nothing scrolls sideways, and opening one moves nothing
    const phoneCtx = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 844 }, reducedMotion: 'reduce', hasTouch: true, isMobile: true });
    const pp = await phoneCtx.newPage();
    await go(pp, `${BASE}/tune?q=mouse`);
    await pp.waitForSelector('.hit-row');
    const inside = [];
    let moved = false;
    for (let i = 0; i < 16; i++) {
        const b = pp.locator('.tip-btn').nth(i);
        await b.scrollIntoViewIfNeeded();
        const top = await pp.evaluate(() => document.querySelector('.panels').getBoundingClientRect().top + scrollY);
        await b.tap();
        const r = await pp.locator('.tip-bubble:not([hidden])').evaluate((e) => { const x = e.getBoundingClientRect(); return { l: x.left, t: x.top, r: x.right, b: x.bottom, w: innerWidth, h: innerHeight, sw: document.documentElement.scrollWidth }; });
        inside.push(r.l >= 0 && r.t >= 0 && r.r <= r.w && r.b <= r.h && r.sw <= r.w);
        moved ||= (await pp.evaluate(() => document.querySelector('.panels').getBoundingClientRect().top + scrollY)) !== top;
        await pp.touchscreen.tap(5, 5); // a press outside
    }
    check('tune tooltips: on a 390 px phone each tooltip opens by tap inside the window, without sideways scrolling', inside.length >= 16 && inside.every(Boolean), inside.join(','));
    check('tune tooltips: opening one shifts nothing in the layout', !moved);
    await phoneCtx.close();
}

// 0.10.0: a call that names no actor is made as the token user (the Security page compares the four kinds of call), and the catalogue pages
// are the user "(system)". A rescued search is logged once and marked; Fuzzphony::logSearch() records it without a second run.
await go(sec, viewing('', 'hana', '&reset=1'));
await go(sec, viewing('salary', 'hana', '&compare=1'));
const cmp = await sec.locator('section[aria-labelledby=compare] tbody tr').evaluateAll((trs) => trs.map((tr) => [...tr.querySelectorAll('th, td')].map((c) => c.innerText.trim().replace(/\s+/g, ' '))));
check('security compare: four calls are listed (no asActor, asActor(Ada), asActor(anonymous), asSystem)', cmp.length === 4 && /No asActor/.test(cmp[0][0]) && /asActor\(Ada\)/.test(cmp[1][0]) && /anonymous/.test(cmp[2][0]) && /asSystem/.test(cmp[3][0]), JSON.stringify(cmp.map((r) => r[0])));
check('security compare: the call without asActor() runs as the signed-in viewer and sees the confidential field of HR', /Hana/.test(cmp[0][1]) && Number(cmp[0][2]) > 0 && Number(cmp[0][3]) > 0, JSON.stringify(cmp[0]));
check('security compare: anonymous (a command, a worker) is refused with ActorRequired, asSystem() sees everything of the company', /refused ActorRequired/.test(cmp[2][2]) && Number(cmp[3][2]) >= Number(cmp[0][2]) && Number(cmp[3][3]) > 0, JSON.stringify([cmp[2], cmp[3]]));
await go(sec, viewing('salary', 'ada', '&reset=1'));
await go(sec, viewing('salary', 'ada', '&compare=1'));
const cmpAda = await sec.locator('section[aria-labelledby=compare] tbody tr').evaluateAll((trs) => trs.map((tr) => [...tr.querySelectorAll('th, td')].map((c) => c.innerText.trim().replace(/\s+/g, ' '))));
check('security compare: without asActor() Ada does not see the confidential field, while asSystem() does', cmpAda.length === 4 && Number(cmpAda[0][3]) === 0 && Number(cmpAda[3][3]) > 0, JSON.stringify([cmpAda[0], cmpAda[3]]));
await go(sec, viewing('salary', 'anonymous', '&compare=1'));
check('security compare: with nobody signed in the call without asActor() is refused (no token)', /refused/.test(await sec.locator('section[aria-labelledby=compare] tbody tr').first().innerText()));

const countOf = async (word) => (await listRows('?index=catalog')).filter((r) => r[4] === word);
const newest = async () => (await listRows('?index=catalog')).slice(0, 8);
const logBefore = await newest();
await page.request.get(`${BASE}/?q=kpttle`);
await page.waitForTimeout(800);
const logAfter = await newest();
const newRows = [...Array(logAfter.length).keys()].find((k) => JSON.stringify(logAfter.slice(k, k + 4)) === JSON.stringify(logBefore.slice(0, 4)));
check('rescue log: a rescued search is listed with the mark "rescued" and the user (system)', logAfter[0]?.[4] === 'kpttle' && logAfter[0][6] === 'rescued' && logAfter[0][1] === '(system)', JSON.stringify(logAfter[0]));
check('rescue log: it is recorded once, not run and logged twice', newRows === 1, `${newRows} new row(s): ${logAfter.slice(0, 3).map((r) => r[4]).join(', ')}`);
const systemOnly = await listRows('?who=(system)');
check('who: the filter for System shows the catalogue searches only', systemOnly.length > 0 && systemOnly.every((r) => r[1] === '(system)' && r[3] === 'catalog'), systemOnly.slice(0, 2).map((r) => r.join('|')).join(' ; '));

await secContext.close();

// ERP page: three admin boxes, the combined box, the sync demonstration, the detail page, the wizard's ERP sample
{
    const erp = await context.newPage();
    erp.setDefaultTimeout(15000);
    await go(erp, BASE + '/erp');
    check('erp: the menu has an ERP entry', (await erp.locator('.nav > a', { hasText: 'ERP' }).count()) === 1);
    check('erp: the page says what it shows', /Shows:/.test(await erp.locator('.about').innerText()));
    await erp.click('input[type=search]');
    await erp.keyboard.type('kovacs budapest', { delay: 40 });
    await erp.waitForSelector('#results .hit-row');
    check('erp people: rows appear while typing, from with() data (name and e-mail)', (await erp.locator('#results .hit-row').count()) > 3 && /@/.test(await erp.locator('#results .row-sub').first().innerText()));
    check('erp people: the matched value of the address is named', /found in the address: [0-9]{4} Budapest/.test(await erp.locator('#results .row-why').first().innerText()), await erp.locator('#results .row-why').first().innerText());
    check('erp people: a muted line shows the matched address with the query word in <mark>, next to the Why line', (await erp.locator('#results .row-match', { hasText: /^Address/i }).count()) > 5 && (await erp.locator('#results .row-match mark', { hasText: /budapest/i }).count()) > 5 && (await erp.locator('#results .row-why').count()) > 5);
    check('erp people: the city facet comes from the many field', (await erp.locator('#results .facet a').count()) >= 1);
    const link = await erp.locator('#results .hit-row .row-title a').first().getAttribute('href');
    check('erp people: the row links to /erp/people/{id}', /^\/erp\/people\/\d+$/.test(link ?? ''), link);
    await erp.selectOption('select[name=created]', '2025');
    await erp.waitForFunction(() => document.querySelector('#results .stat-caption') !== null);
    check('erp people: the created filter keeps the search working', (await erp.locator('#results .stat-caption').count()) === 1 && (await erp.locator('#results .callout.is-bad').count()) === 0);
    await go(erp, BASE + link);
    check('erp detail: the customer, addresses and orders are listed', (await erp.locator('h1').innerText()).length > 2 && (await erp.locator('section[aria-labelledby=a] .row').count()) >= 1);
    // the two switches of the People tab use the real engine: rank: best (index people) against the default ranking (people_whole), and manyMatch('single')
    await go(erp, BASE + '/erp?tab=people');
    const bestBox = erp.getByRole('checkbox', { name: 'Rank by the best address' });
    const singleBox = erp.getByRole('checkbox', { name: 'One address must match all words' });
    check('erp people: two switches with labels, the best-address ranking on and the single-address match off', (await bestBox.isChecked()) && !(await singleBox.isChecked()));
    const hits = async () => parseInt((await erp.locator('#results .stat-caption').innerText()).replace(/[\s,]/g, ''), 10);
    const titles = async () => (await erp.locator('#results .row-title').allTextContents()).map((t) => t.trim()).join('|');
    const note = async () => (await erp.locator('[data-address-note]').innerText()).replace(/\s+/g, ' ');
    await erp.locator('.examples-row .chip', { hasText: 'fő utca szeged' }).click();
    await erp.waitForFunction(() => /rank: best/.test(document.querySelector('[data-address-note]')?.textContent ?? ''));
    const bestTotal = await hits();
    const bestOrder = await titles();
    check('erp people: the chip "fő utca szeged" finds people by the words of an address, rows say which address matched', bestTotal > 100 && /found in (the best )?address: [0-9]{4} [^,]+, /.test((await erp.locator('#results .row-why').first().innerText()).replace(/the address/, 'address')), String(bestTotal));
    check('erp people: the explanation names rank: best', /one address with every word comes before words spread over two addresses/.test(await note()), await note());
    await singleBox.check();
    await erp.waitForFunction(() => /manyMatch/.test(document.querySelector('[data-address-note]')?.textContent ?? ''));
    const singleTotal = await hits();
    check('erp people: "one address must match all words" keeps fewer people, not none', singleTotal > 0 && singleTotal < bestTotal, `${singleTotal} of ${bestTotal}`);
    const whys = await erp.locator('#results .row-why').allTextContents();
    check('erp people: every kept person has one address with all three words', whys.length > 5 && whys.every((w) => /Szeged, Fő utca/.test(w)), whys.find((w) => !/Szeged, Fő utca/.test(w)) ?? '');
    check('erp people: the address shows in the URL (single=1), a reload keeps the switch', (await erp.evaluate(() => location.search)).includes('single=1') && (await (async () => { await go(erp, erp.url()); return singleBox.isChecked(); })()));
    await singleBox.uncheck();
    await bestBox.uncheck();
    await erp.waitForFunction(() => /default ranking/.test(document.querySelector('[data-address-note]')?.textContent ?? ''));
    check('erp people: without the best-address ranking the same people are found, in another order', (await hits()) === bestTotal && (await titles()) !== bestOrder, `${await hits()} vs ${bestTotal}`);
    check('erp people: the default ranking comes from the second index (people_whole)', (await erp.locator('#results .flag', { hasText: 'people_whole' }).count()) > 5);
    await singleBox.check();
    await erp.waitForFunction(() => /manyMatch/.test(document.querySelector('[data-address-note]')?.textContent ?? ''));
    check('erp people: the single-address match takes the best-address ranking along', (await hits()) === singleTotal, `${await hits()} vs ${singleTotal}`);
    // the Why line of the strict mode names ONE address; an active city filter adds the line with the address of that city; the facet links keep the switches
    await go(erp, BASE + '/erp?tab=people&q=' + encodeURIComponent('fő utca szeged') + '&single=1');
    const strictWhys = await erp.locator('#results .row-why').allTextContents();
    check('erp people: strict mode, the Why line names ONE address that holds all the words, no partial-match address', strictWhys.length > 5 && strictWhys.length === (await erp.locator('#results .hit-row').count()) && strictWhys.every((w) => /Why:\s*one address holds all the words: [0-9]{4} Szeged, Fő utca/.test(w) && !/found in/.test(w) && !/Budapest/.test(w)), strictWhys.find((w) => !/one address holds/.test(w) || /found in/.test(w)) ?? '');
    await go(erp, BASE + '/erp?tab=people&q=kovacs&city=Budapest');
    const cityWhys = await erp.locator('#results .row-why').allTextContents();
    check('erp people: an active city filter shows the line "city filter Budapest: <address>" in every row', cityWhys.length > 5 && cityWhys.every((w) => /city filter Budapest: [0-9]{4} Budapest, /.test(w)), cityWhys.find((w) => !/city filter Budapest: /.test(w)) ?? '');
    // same_row_as: in the strict mode the city is the city of the address that holds the words; the facet number is the hit count after the click
    await go(erp, BASE + '/erp?tab=people&q=' + encodeURIComponent('fő utca szeged') + '&single=1');
    const strictFacets = await erp.locator('#results .facet a').allTextContents();
    check('erp people: strict mode, the facet lists only the city of the address that holds the words (no Budapest from the other address)', strictFacets.length === 1 && /Szeged/.test(strictFacets[0]), strictFacets.join(' | '));
    const szeged = erp.locator('#results .facet a', { hasText: 'Szeged' }).first();
    const facetText = await szeged.locator('span').last().innerText();
    const facetNumber = Number(facetText.replace(/[^0-9]/g, ''));
    await szeged.click();
    await erp.waitForURL(/city=Szeged/);
    await erp.waitForSelector('#results .hit-row');
    const strictCityHits = await hits();
    check('erp people: strict mode, the city facet number equals the hit count after the click (exact counts)', facetNumber > 100 && facetNumber === strictCityHits && !facetText.includes('+'), `${facetNumber} vs ${strictCityHits}`);
    const strictCityWhys = await erp.locator('#results .row-why').allTextContents();
    check('erp people: strict mode with a city: the Why line names the one address, which is in that city; no separate city filter line', strictCityWhys.length > 5 && strictCityWhys.every((w) => /one address holds all the words: [0-9]{4} Szeged, Fő utca [0-9]+ \(in Szeged/.test(w) && !/city filter Szeged:/.test(w)), strictCityWhys.find((w) => !/one address holds all the words: [0-9]{4} Szeged, Fő utca/.test(w)) ?? '');
    check('erp people: the note explains the coupling with the Orosz example', /same_row_as: address/.test(await note()) && /Orosz/.test(await note()), await note());
    await go(erp, BASE + '/erp?tab=people&q=' + encodeURIComponent('fő utca szeged') + '&city=Szeged');
    const looseCityHits = await hits();
    check('erp people: the default mode (document-level city) finds more people than the strict one, and keeps the "city filter" line', looseCityHits > strictCityHits && (await erp.locator('#results .row-why').first().innerText()).includes('city filter Szeged:'), `${looseCityHits} vs ${strictCityHits}`);
    for (const [qs, best, single] of [['best=0', false, false], ['single=1', true, true]]) {
        await go(erp, BASE + '/erp?tab=people&q=kovacs&' + qs);
        const facetHref = (await erp.locator('#results .facet a').first().getAttribute('href')) ?? '';
        check(`erp people: a city facet link keeps ${qs}`, facetHref.includes(qs) && facetHref.includes('city='), facetHref);
        await erp.locator('#results .facet a').first().click();
        await erp.waitForURL(/city=/);
        await erp.waitForSelector('#results .hit-row');
        const removeHref = (await erp.locator('#results .facet a[aria-current=true]').first().getAttribute('href')) ?? '';
        check(`erp people: after the facet click the switches still read ${qs}, and the remove-filter link keeps them`, (await bestBox.isChecked()) === best && (await singleBox.isChecked()) === single && removeHref.includes(qs) && !removeHref.includes('city='), `${best}/${single} ${removeHref}`);
    }
    await go(erp, BASE + '/erp?tab=people&q=kovacs&best=0');
    check('erp people: a search that does not touch the addresses is the same with every switch', (await hits()) > 100 && (await erp.locator('#results .callout.is-bad').count()) === 0);
    await go(erp, BASE + '/erp?tab=companies');
    await erp.click('input[type=search]');
    await erp.keyboard.type('10079190-1-12', { delay: 30 });
    await erp.waitForSelector('#results .hit-row');
    check('erp companies: a tax number finds the company as an exact code', (await erp.locator('#results .hit-row').count()) === 1 && /exact code/.test(await erp.locator('#results .row-why').first().innerText()), await erp.locator('#results .row-why').first().innerText());
    await go(erp, BASE + '/erp?tab=companies&q=contact:simon');
    check('erp companies: the matched contact person shows as a muted line with the word in <mark>', (await erp.locator('#results .row-match mark', { hasText: /simon/i }).count()) >= 1);
    check('erp companies: a contact person is searched as a field', (await erp.locator('#results .hit-row').count()) >= 1 && /contact person/.test(await erp.locator('#results .row-why').first().innerText()));
    // the result list takes the width of the page whether or not there is a facet column (companies have none), at a laptop and a phone width
    for (const [w, h] of [[1280, 800], [375, 800]]) {
        await erp.setViewportSize({ width: w, height: h });
        for (const url of ['/erp?tab=companies&q=simon', '/erp?tab=people&q=kovacs', '/erp?tab=orders&q=ORD-2025', '/erp?tab=combined&q=kovacs']) {
            await go(erp, BASE + url);
            await erp.waitForSelector('#results .list');
            const g = await erp.evaluate(() => {
                const l = document.querySelector('#results .list').getBoundingClientRect();
                const m = document.querySelector('.page').getBoundingClientRect();
                return { w: l.width, left: l.left, right: l.right, pw: m.width, pl: m.left, pr: m.right, over: document.documentElement.scrollWidth - document.documentElement.clientWidth };
            });
            check(`erp layout ${w} px ${url}: the list is wide (>= 280 px, >= 40% of the page), inside the page, no horizontal scroll`, g.w >= 280 && g.w >= 0.4 * g.pw && g.left >= g.pl - 1 && g.right <= g.pr + 1 && g.over <= 0, JSON.stringify(g));
        }
    }
    await erp.setViewportSize({ width: 1280, height: 720 });
    await go(erp, BASE + '/erp?tab=orders&q=ORD-2026-044127');
    check('erp orders: an order number finds exactly that order', (await erp.locator('#results .hit-row').count()) === 1 && /ORD-2026-044127/.test(await erp.locator('#results .row-title').first().innerText()));
    await go(erp, BASE + '/erp?tab=orders&q=ORD-2025');
    check('erp orders: a beginning of a code finds orders, with a status facet', (await erp.locator('#results .hit-row').count()) > 5 && (await erp.locator('#results .facet a').count()) >= 3);
    await erp.selectOption('select[name=total]', 'large');
    await erp.waitForFunction(() => document.querySelector('#results .stat-caption') !== null);
    check('erp orders: the total range filter works', (await erp.locator('#results .callout.is-bad').count()) === 0);
    await go(erp, BASE + '/erp?tab=combined&q=kovacs');
    check('erp combined: both answers side by side, each hit with an index and a kind badge', (await erp.locator('#results .two-up > section').count()) === 2 && (await erp.locator('#results .hit-row .flag').count()) >= 4);
    const siteKinds = await erp.locator('#results section').first().locator('.flag.is-ok').allTextContents();
    check('erp combined: the multi-source index says the kind of each hit (person, company, order)', siteKinds.length > 0 && siteKinds.every((k) => ['person', 'company', 'order'].includes(k.trim())), siteKinds.join(','));
    await go(erp, BASE + '/erp?tab=combined&mode=federated&q=kft');
    check('erp combined: a single-source hit shows no kind badge (it equals its index)', (await erp.locator('#results .flag.is-ok').count()) === 0);
    check('erp combined: the federated mode alone lists hits of an index each', (await erp.locator('#results section').count()) === 1 && (await erp.locator('#results .flag').count()) > 0);
    check('erp combined: the difference table links the documentation', (await erp.locator('a[href*="searching.md#federated-search"]').count()) === 1);
    await go(erp, BASE + '/erp?tab=combined&q=ORD-2025');
    check('erp combined: order numbers are found as orders', (await erp.locator('#results .flag.is-ok', { hasText: 'order' }).count()) > 0);

    await go(erp, BASE + '/erp?tab=combined&mode=site&q=kovacs&kind=orders');
    check('erp combined: the kind chip limits the site panel to orders and is marked current', (await erp.locator('.kind-chips a[aria-current=true]').innerText()) === 'orders' && (await erp.locator('#results .hit-row .flag.is-ok').allTextContents()).every((k) => k.trim() === 'order'));
    await go(erp, BASE + '/erp?tab=combined&q=ORD-2025-00003');
    check('erp combined: a cut-off order number finds ORD-2025-000030 in the federated panel', (await erp.locator('#results').innerText()).includes('ORD-2025-000030'));

    // the sync demonstration: move an address, see which indexes refreshed, undo
    await go(erp, BASE + '/erp?tab=sync');
    check('erp sync: the page explains the triggers (one set for the indexes)', /one trigger set for 2 indexes/.test(await erp.locator('#triggers-title + p').innerText()));
    if (await erp.getByRole('button', { name: 'Undo' }).isEnabled()) {
        await erp.getByRole('button', { name: 'Undo' }).click();
        await erp.waitForSelector('#idx-title');
    }
    await erp.getByRole('button', { name: 'Move this address to Sopron' }).click();
    await erp.waitForFunction(() => document.querySelectorAll('[data-sync-target=panel] .flag.is-ok').length === 2, null, { timeout: 30000 });
    const panel = await erp.locator('[data-sync-target=panel]').innerText();
    check('erp sync: people and site were refreshed, orders and companies were not', /people[\s\S]*refreshed/.test(panel) && (panel.match(/not refreshed/gi) ?? []).length === 2, panel.slice(0, 200));
    check('erp sync: the search finds the customer in the new city after the refresh', /is found[\s\S]*found in the address: [0-9]{4} Sopron/.test(panel), panel);
    check('erp sync: the button for the moved city is disabled', await erp.getByRole('button', { name: 'Move this address to Sopron' }).isDisabled());
    await erp.getByRole('button', { name: 'Undo' }).click();
    await erp.waitForFunction(() => document.querySelectorAll('[data-sync-target=panel] .flag.is-ok').length === 2 && /Moved from Sopron/.test(document.querySelector('[data-sync-target=panel]').innerText), null, { timeout: 30000 });
    check('erp sync: Undo puts the original city back', await erp.getByRole('button', { name: 'Undo' }).isDisabled());
    const bad = await erp.request.post(BASE + '/erp/sync', { form: { to: 'sopron', _token: 'nope' } });
    check('erp sync: a POST without a valid token is refused', bad.status() === 403, String(bad.status()));
    check('erp sync: GET is not allowed', (await erp.request.get(BASE + '/erp/sync')).status() === 405);

    // the wizard's ERP sample
    await go(erp, BASE + '/under-the-hood/wizard');
    await erp.getByRole('link', { name: 'Load the ERP sample' }).click();
    await idle(erp);
    await erp.waitForSelector('#decisions');
    const erpYaml = await erp.locator('details pre').first().textContent();
    check('wizard ERP sample: many fields, a code field, returnable and column-aware watches are in the YAML', /many:/.test(erpYaml) && /code: true/.test(erpYaml) && /returnable:/.test(erpYaml) && /columns:/.test(erpYaml), erpYaml.slice(0, 100));
    check('wizard ERP sample: a definition class is offered and there is no error', /#\[AsIndexDefinition\('customers'\)\]/.test(await erp.locator('details pre').nth(2).textContent()) && (await erp.locator('.callout.is-bad').count()) === 0);
    check('wizard ERP sample: notes per part', (await erp.locator('#decisions ~ ul .row').count()) >= 8);
    await erp.close();
}

// The search box of the header (every page): one text over every index, the hits grouped by index.
{
    const magicOpen = async (pg, how = 'Control+k') => {
        await pg.keyboard.press(how);
        await pg.waitForSelector('dialog.magic[open]');
    };
    const typeIn = async (pg, text) => {
        // the answer of the text (an older group on screen is no answer): wait for its request to be done and the spinner off
        const answered = pg.waitForResponse((r) => r.url().includes('/magic?') && new URL(r.url()).searchParams.get('q') === text);
        await pg.locator('dialog.magic input').fill('');
        await pg.locator('dialog.magic input').pressSequentially(text, { delay: 40 });
        await answered;
        await pg.waitForFunction(() => !document.querySelector('.magic-spinner').classList.contains('is-on'));
    };
    const groupTitles = (pg) => pg.locator('dialog.magic .magic-heading > span:first-child').allTextContents();
    const mctx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
    const m = await mctx.newPage();
    m.setDefaultTimeout(8000);
    const magicRequests = [];
    m.on('request', (r) => r.url().includes('/magic?') && magicRequests.push(r.url()));
    await go(m, BASE + '/');
    check('magic: the header has a button for it, with an accessible name and the keyboard shortcut', (await m.locator('.toolbar button.magic-open[aria-haspopup=dialog]', { hasText: 'Search everything' }).count()) === 1 && (await m.locator('.magic-open').getAttribute('aria-keyshortcuts')) === 'Control+K Meta+K');
    check('magic: the dialog is closed at first', (await m.locator('dialog.magic[open]').count()) === 0);
    await magicOpen(m);
    check('magic: Ctrl+K opens it (a modal dialog) and the cursor is in its field', await m.evaluate(() => document.activeElement === document.querySelector('dialog.magic input') && document.querySelector('dialog.magic').matches(':modal')));
    check('magic: the field is a combobox over a listbox, named', await m.evaluate(() => { const i = document.querySelector('dialog.magic input'); return i.getAttribute('role') === 'combobox' && i.getAttribute('aria-controls') === 'magic-list' && document.getElementById('magic-list').getAttribute('role') === 'listbox' && i.getAttribute('aria-label').length > 10 && document.querySelector('dialog.magic').getAttribute('aria-labelledby') === 'magic-title'; }));
    check('magic: before typing it shows the help and example chips, and links the ERP combined tab', (await m.locator('dialog.magic .magic-state .chip').count()) >= 4 && (await m.locator('dialog.magic .magic-foot a[href*="tab=combined"]').count()) === 1);
    await m.locator('dialog.magic .magic-state .chip', { hasText: 'kovacs' }).click();
    await m.waitForSelector('dialog.magic .magic-group');
    check('magic: an example chip fills the field and searches', (await m.locator('dialog.magic input').inputValue()) === 'kovacs' && (await m.locator('dialog.magic .magic-item').count()) > 0);

    await typeIn(m, 'kovacs');
    const titles = await groupTitles(m);
    check('magic: "kovacs" is grouped by index: people, companies and orders', ['People', 'Companies', 'Orders'].every((t) => titles.includes(t)), titles.join(','));
    check('magic: the groups hold only rows of their own index (each group has a role=group named by its heading)', await m.evaluate(() => [...document.querySelectorAll('dialog.magic .magic-group')].every((g) => g.getAttribute('role') === 'group' && document.getElementById(g.getAttribute('aria-labelledby'))?.parentElement === g)));
    const counts = await m.locator('dialog.magic .magic-count').allTextContents();
    check('magic: every group says how many hits it has', counts.length === titles.length && counts.every((c) => /^[\d,]+\+? hits?$/.test(c.trim())), counts.join(','));
    check('magic: a group shows at most three rows, and a link to all of them in the index page with the text', await m.evaluate(() => [...document.querySelectorAll('dialog.magic .magic-group')].every((g) => g.querySelectorAll('.magic-item:not(.magic-all)').length <= 3 && /^All [\d,]+\+? in /.test(g.querySelector('.magic-all').textContent))));
    check('magic: "all in People" goes to the People tab of the ERP page with the text', (await m.locator('dialog.magic .magic-group[data-index=people] .magic-all').getAttribute('href')) === '/erp?tab=people&q=kovacs');
    check('magic: the people rows link to the detail page', await m.evaluate(() => [...document.querySelectorAll('dialog.magic .magic-group[data-index=people] .magic-item:not(.magic-all)')].every((a) => /^\/erp\/people\/\d+$/.test(a.getAttribute('href')))));
    check('magic: the orders rows link to the order page', await m.evaluate(() => [...document.querySelectorAll('dialog.magic .magic-group[data-index=orders] .magic-item:not(.magic-all)')].every((a) => /^\/erp\/orders\/\d+$/.test(a.getAttribute('href')))));
    check('magic: no badge where the kind is the index (a single-source index)', (await m.locator('dialog.magic .magic-item .flag').count()) === 0);
    check('magic: a title and a line under it on a row', await m.evaluate(() => { const a = document.querySelector('dialog.magic .magic-group[data-index=people] .magic-item'); return a.querySelector('.magic-title').textContent.length > 2 && a.querySelector('.magic-sub').textContent.includes('@'); }));
    check('magic: the footer names the viewer of the intranet notes and the time', /Intranet notes as Ada · [\d.,]+ ms/.test(await m.locator('dialog.magic [data-magic-target=note]').innerText()), await m.locator('dialog.magic [data-magic-target=note]').innerText());

    // the keyboard
    await m.locator('dialog.magic input').focus();
    await m.keyboard.press('ArrowDown');
    const first = await m.evaluate(() => { const a = document.querySelector('dialog.magic .magic-item.is-active'); return { id: a?.id, sel: a?.getAttribute('aria-selected'), ad: document.querySelector('dialog.magic input').getAttribute('aria-activedescendant'), href: a?.getAttribute('href'), firstId: document.querySelector('dialog.magic .magic-item').id }; });
    check('magic: ArrowDown marks the first row and the field points at it (aria-activedescendant)', first.id === first.firstId && first.sel === 'true' && first.ad === first.id, JSON.stringify(first));
    await m.keyboard.press('ArrowDown');
    check('magic: ArrowDown again moves to the next', (await m.evaluate(() => document.querySelectorAll('dialog.magic .magic-item')[1].classList.contains('is-active'))) === true);
    await m.keyboard.press('ArrowUp');
    await m.keyboard.press('ArrowUp');
    const wrapped = await m.evaluate(() => { const all = [...document.querySelectorAll('dialog.magic .magic-item')]; return all.at(-1).classList.contains('is-active') && all.filter((a) => a.classList.contains('is-active')).length === 1; });
    check('magic: ArrowUp from the top wraps to the last link', wrapped);
    await m.keyboard.press('Home');
    await m.keyboard.press('Enter');
    await m.waitForURL(/\/erp\/people\/\d+/);
    check('magic: Enter follows the marked row (the person page)', /\/erp\/people\/\d+$/.test(m.url()), m.url());

    // Escape, the focus goes back, "/" on a page without a field of its own
    await go(m, BASE + '/under-the-hood/doctor');
    await m.keyboard.press('/');
    await m.waitForSelector('dialog.magic[open]');
    check('magic: "/" opens it on a page that has no search field of its own', true);
    await m.keyboard.press('Escape');
    await m.waitForFunction(() => !document.querySelector('dialog.magic').open);
    check('magic: Escape closes it', (await m.locator('dialog.magic[open]').count()) === 0);
    await m.waitForTimeout(150); // the close event is a task of its own
    check('magic: and the cursor goes back to what had it (the page, not the field)', await m.evaluate(() => !document.activeElement?.closest('dialog.magic')), await m.evaluate(() => document.activeElement?.outerHTML.slice(0, 80)));
    await m.locator('.magic-open').click();
    await m.waitForSelector('dialog.magic[open]');
    check('magic: the header button opens it too', true);
    await m.keyboard.press('Tab');
    await m.keyboard.press('Tab');
    await m.keyboard.press('Tab');
    await m.keyboard.press('Tab');
    check('magic: the focus stays inside while it is open (a modal)', await m.evaluate(() => document.activeElement?.closest('dialog.magic') !== null));
    await m.mouse.click(5, 400);
    await m.waitForFunction(() => !document.querySelector('dialog.magic').open);
    check('magic: a click on the backdrop closes it', true);
    await go(m, BASE + '/');
    await m.keyboard.press('/');
    check('magic: "/" on a page with its own field still focuses that field', (await m.evaluate(() => document.activeElement?.matches('input[type=search]'))) === true && (await m.locator('dialog.magic[open]').count()) === 0);
    await m.keyboard.press('Escape');

    // the catalogue and the debounce
    await magicOpen(m);
    magicRequests.length = 0;
    await m.locator('dialog.magic input').pressSequentially('wireless mouse', { delay: 30 });
    await m.waitForSelector('dialog.magic .magic-group[data-index=catalog]');
    await m.waitForTimeout(400);
    check('magic: typing waits for a pause: 14 keystrokes are not 14 requests', magicRequests.length >= 1 && magicRequests.length <= 4, String(magicRequests.length));
    check('magic: the results are those of the whole text (the catalogue group is there and holds the words)', (await groupTitles(m)).includes('Catalogue') && /mouse/i.test(await m.locator('dialog.magic .magic-group[data-index=catalog] .magic-title').first().innerText()));
    check('magic: a catalogue row links to the catalogue page with its name', /^\/\?q=/.test((await m.locator('dialog.magic .magic-group[data-index=catalog] .magic-item').first().getAttribute('href')) ?? ''));
    check('magic: "all in Catalogue" goes to the catalogue with the typed text', (await m.locator('dialog.magic .magic-group[data-index=catalog] .magic-all').getAttribute('href')) === '/?q=wireless%20mouse');
    const live = await m.locator('dialog.magic [role=status]').innerText();
    check('magic: a status line for screen readers says how many hits in how many indexes', /^[\d,]+ hits in \d indexes?\.$/.test(live), live);

    // nothing found, an error, clear
    await typeIn(m, 'qzxjvkw');
    check('magic: nothing found says so, and keeps the example chips', /Nothing found for “qzxjvkw”/.test(await m.locator('dialog.magic .magic-state').innerText()) && (await m.locator('dialog.magic .magic-state .chip').count()) >= 4);
    await m.locator('dialog.magic .magic-clear').click();
    check('magic: the clear button empties the field and shows the help again', (await m.locator('dialog.magic input').inputValue()) === '' && (await m.locator('dialog.magic .magic-group').count()) === 0 && /One box for the whole demo/.test(await m.locator('dialog.magic .magic-state').innerText()));
    await m.route('**/magic?*', (route) => route.fulfill({ status: 500, contentType: 'application/json', body: '{"error":"The search is down."}' }));
    await m.locator('dialog.magic input').fill('kovacs');
    await m.locator('dialog.magic input').press('x');
    await m.waitForSelector('dialog.magic .magic-state.is-error');
    check('magic: an error is shown as an alert, not as empty results', (await m.locator('dialog.magic [role=alert]').innerText()) === 'The search is down.');
    await m.unroute('**/magic?*');
    await m.route('**/magic?*', (route) => route.abort());
    await m.locator('dialog.magic input').press('y');
    await m.waitForFunction(() => /could not be reached/.test(document.querySelector('dialog.magic .magic-state').innerText));
    check('magic: an unreachable server is an error too', true);
    await m.unroute('**/magic?*');
    await typeIn(m, 'kovacs');
    check('magic: and the next text searches again after an error', (await m.locator('dialog.magic .magic-group').count()) > 0);
    const axeOpen = await new AxeBuilder({ page: m }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']).analyze();
    check('magic: the open dialog with results has no axe violation', axeOpen.violations.length === 0, axeOpen.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
    check('magic: and no horizontal overflow', (await m.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)) === 0);
    await m.keyboard.press('Escape');
    await mctx.close();

    // the endpoint
    const api = await browser.newContext();
    const empty = await (await api.request.get(BASE + '/magic?q=')).json();
    check('magic endpoint: an empty text is an empty answer', empty.groups.length === 0 && empty.q === '');
    check('magic endpoint: only GET', (await api.request.post(BASE + '/magic?q=kovacs')).status() === 405);
    const long = await (await api.request.get(BASE + '/magic?q=' + 'a'.repeat(300))).json();
    check('magic endpoint: a long text is cut to 100 characters', long.q.length === 100);
    const kov = await (await api.request.get(BASE + '/magic?q=kovacs')).json();
    check('magic endpoint: no raw row lookups needed: every row has its title, line, kind and url', kov.groups.every((g) => g.rows.every((r) => r.title !== '' && typeof r.sub === 'string' && r.kind && r.url.startsWith('/'))));
    check('magic endpoint: the language index of the page is searched, not all five: only one language group at most', ((await (await api.request.get(BASE + '/magic?q=lamp&lang=de')).json()).groups.filter((g) => g.index.startsWith('lang_')).length) <= 1);
    await api.close();

    // the language follows the page, the intranet follows the viewer (each context is a new visitor: Ada first)
    const lang = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
    const lp = await lang.newPage();
    lp.setDefaultTimeout(8000);
    await go(lp, BASE + '/languages?lang=hu');
    await magicOpen(lp);
    await typeIn(lp, 'lámpa');
    const hu = await groupTitles(lp);
    check('magic: on the Hungarian page the language group is the Hungarian products', hu.includes('Hungarian products') && !hu.some((t) => /English|German|French|Spanish/.test(t)), hu.join(','));
    check('magic: its "all" link opens the Languages page in Hungarian with the text', /^\/languages\?lang=hu&q=/.test((await lp.locator('dialog.magic .magic-group[data-index=lang_hu] .magic-all').getAttribute('href')) ?? ''));
    await lp.keyboard.press('Escape');
    await go(lp, BASE + '/languages?lang=de');
    await magicOpen(lp);
    await typeIn(lp, 'Haus');
    check('magic: on the German page it is the German products', (await groupTitles(lp)).includes('German products'));
    await lp.keyboard.press('Escape');
    await go(lp, BASE + '/');
    await magicOpen(lp);
    await typeIn(lp, 'lamp');
    check('magic: elsewhere it is English', (await groupTitles(lp)).includes('English products'));
    await lp.keyboard.press('Escape');

    await lp.waitForTimeout(10500); // the endpoint's rate limit window
    const asViewer = async (id, text) => {
        await go(lp, BASE + `/under-the-hood/security?as=${id}`);
        await go(lp, BASE + '/');
        await magicOpen(lp);
        await typeIn(lp, text);
        const t = await groupTitles(lp);
        const note = await lp.locator('dialog.magic [data-magic-target=note]').innerText();
        await lp.keyboard.press('Escape');

        return { t, note };
    };
    const ada = await asViewer('ada', 'budget');
    check('magic: Ada (ROLE_USER) gets the intranet notes group', ada.t.includes('Intranet notes') && /as Ada/.test(ada.note), ada.t.join(',') + ' / ' + ada.note);
    const eve = await asViewer('eve', 'budget');
    check('magic: Eve (no ROLE_USER) gets no intranet group, the other indexes still answer', !eve.t.includes('Intranet notes') && /as Eve/.test(eve.note), eve.t.join(',') + ' / ' + eve.note);
    const nobody = await asViewer('anonymous', 'kovacs');
    check('magic: anonymous gets no intranet group and the note says nobody is signed in', !nobody.t.includes('Intranet notes') && /nobody is signed in/.test(nobody.note) && nobody.t.includes('People'), nobody.t.join(',') + ' / ' + nobody.note);
    const hana = await asViewer('hana', 'salary');
    check('magic: Hana (HR) gets the intranet group', hana.t.includes('Intranet notes') && /as Hana/.test(hana.note), hana.t.join(','));
    const ids = (r) => r.groups.filter((g) => g.index === 'intranet').flatMap((g) => g.rows.map((x) => x.title)).join('|');
    const hanaRows = await (await lp.request.get(BASE + '/magic?q=budget')).json();
    const hanaSalary = await (await lp.request.get(BASE + '/magic?q=salary')).json();
    await go(lp, BASE + '/under-the-hood/security?as=ada');
    const adaSalary = await (await lp.request.get(BASE + '/magic?q=salary')).json();
    check('magic: a word only in the confidential field finds a note for Hana (ROLE_HR) and none for Ada (the field is not searched for her)', ids(hanaSalary) !== '' && ids(adaSalary) === '', ids(hanaSalary) + ' / ' + ids(adaSalary));
    await go(lp, BASE + '/under-the-hood/security?as=bob');
    const bobRows = await (await lp.request.get(BASE + '/magic?q=budget')).json();
    check('magic: Bob (the other company) sees other notes than Hana (the tenant is the viewer\'s company)', ids(hanaRows) !== '' && ids(bobRows) !== '' && ids(hanaRows) !== ids(bobRows), ids(hanaRows) + ' vs ' + ids(bobRows));
    await lang.close();

    // a phone: a full-screen sheet
    const phone = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 844 }, reducedMotion: 'reduce', hasTouch: true });
    const ph = await phone.newPage();
    ph.setDefaultTimeout(8000);
    await go(ph, BASE + '/erp');
    check('magic: on a phone the header button is a touch target of at least 44 px', (await ph.locator('.magic-open').boundingBox()).width >= 44 && (await ph.locator('.magic-open').boundingBox()).height >= 44);
    await ph.locator('.magic-open').tap();
    await ph.waitForSelector('dialog.magic[open]');
    await ph.locator('dialog.magic input').pressSequentially('kovacs', { delay: 40 });
    await ph.waitForSelector('dialog.magic .magic-group');
    const box = await ph.locator('dialog.magic').boundingBox();
    check('magic: on a phone it is a full-screen sheet', box.width === 390 && box.height === 844 && box.x === 0 && box.y === 0, JSON.stringify(box));
    check('magic: the sheet has a Close button with a visible label and no horizontal overflow', (await ph.locator('dialog.magic .magic-close-text').isVisible()) && (await ph.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)) === 0);
    const axePhone = await new AxeBuilder({ page: ph }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']).analyze();
    check('magic: the phone sheet has no axe violation', axePhone.violations.length === 0, axePhone.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
    await ph.locator('dialog.magic .magic-close').tap();
    await ph.waitForFunction(() => !document.querySelector('dialog.magic').open);
    check('magic: Close closes the sheet', true);
    await phone.close();

    // the endpoint is rate limited for each client address (last: it uses up the window)
    const burst = await browser.newContext();
    const codes = await Promise.all(Array.from({ length: 90 }, () => burst.request.get(BASE + '/magic?q=kovacs').then((r) => r.status())));
    check('magic endpoint: it is rate limited (429 with Retry-After) past 60 searches in 10 seconds', codes.includes(429) && codes.includes(200), String(codes.filter((c) => c === 429).length));
    const limited = await burst.request.get(BASE + '/magic?q=kovacs');
    check('magic endpoint: the refusal says when to try again', limited.status() !== 429 || (Number(limited.headers()['retry-after']) >= 1 && /Try again/.test((await limited.json()).error)));
    await burst.close();
    await new Promise((r) => setTimeout(r, 10500));
}

// ---- the Linkage page: chips fill the form from real rows, results with explanation, the address holds the state, the other tabs, a phone
{
    const ctx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
    const lk = await ctx.newPage();
    lk.setDefaultTimeout(15000);
    const errors = [];
    lk.on('pageerror', (e) => errors.push(e.message));
    await go(lk, BASE + '/linkage');
    check('linkage: the menu has the Linkage dropdown last, after a separator, with Lookup marked as the current page', (await lk.locator('.nav > :last-child.menu-linkage').count()) === 1 && (await lk.locator('.nav > .nav-sep + .menu-linkage').count()) === 1 && (await lk.locator('.menu-linkage .menu-panel a').allTextContents()).map((t) => t.trim()).join('|') === 'Lookup|Clusters|Review|Quality|Privacy|Processing|Live changes|Places|Security' && (await lk.locator('.menu-linkage a[aria-current=page]').textContent()).trim() === 'Lookup');
    const chipCount = await lk.locator('.lk-examples .chip').count();
    check('linkage: the examples show the Hungarian chips first (a Hungarian | English switch, switch at the top beside Person | Company, above the form)', chipCount >= 5 && (await lk.evaluate(() => { const sw = document.querySelector('[aria-label="Language of the examples"]'); return sw.getBoundingClientRect().bottom <= document.querySelector('.lk-form').getBoundingClientRect().top; })) && (await lk.locator('.lk-examples .chip').filter({ hasText: 'no match' }).count()) === 1 && (await lk.locator('.lk-switches [aria-label="Language of the examples"] a[aria-current=page]').innerText()) === 'Hungarian' && !new URL(lk.url()).searchParams.has('lang'), String(chipCount));
    const huChips = (await lk.locator('.lk-examples .chip').allInnerTexts()).join('|');
    await lk.locator('.lk-switches [aria-label="Language of the examples"] a', { hasText: 'English' }).click();
    await lk.waitForURL(/lang=en/);
    check('linkage: the English switch shows the other chips, keeps one "no match" and puts lang=en into the address', (await lk.locator('.lk-examples .chip').count()) >= 5 && (await lk.locator('.lk-examples .chip').allInnerTexts()).join('|') !== huChips && (await lk.locator('.lk-examples .chip').filter({ hasText: 'no match' }).count()) === 1 && new URL(lk.url()).searchParams.get('lang') === 'en');
    await lk.goBack();
    await lk.waitForSelector('.lk-examples .chip');
    check('linkage: Back returns to the Hungarian chips', !new URL(lk.url()).searchParams.has('lang') && (await lk.locator('.lk-examples .chip').allInnerTexts()).join('|') === huChips);
    await lk.goForward();
    await lk.waitForURL(/lang=en/);
    check('linkage: Forward returns to the English chips', (await lk.locator('.lk-switches [aria-label="Language of the examples"] a[aria-current=page]').innerText()) === 'English');
    check('linkage: the examples sit above the form (switches, chips, form)', await lk.evaluate(() => document.querySelector('.lk-examples .chips').getBoundingClientRect().bottom <= document.querySelector('.lk-form').getBoundingClientRect().top));
    check('linkage: the English switch gives English placeholders, no tax id field and a note', (await lk.inputValue('#lk-name')) === '' && (await lk.getAttribute('#lk-name', 'placeholder')) === 'William Smith' && (await lk.locator('#lk-tax_id').count()) === 0 && /no tax id/.test(await lk.locator('.lk-note').innerText()));
    await go(lk, BASE + '/linkage?c=en-typo');
    check('linkage: a c=en-... link selects English by itself', (await lk.locator('.lk-switches [aria-label="Language of the examples"] a[aria-current=page]').innerText()) === 'English' && (await lk.locator('.lk-examples .chip[aria-pressed=true]').count()) <= 1);
    if ((await lk.locator('.lk-examples .chip[aria-pressed=true]').count()) === 0) skip('linkage: the en-typo chip is pressed', 'the small register has no row for that example (it needs the larger one)');
    await go(lk, BASE + '/linkage');
    check('linkage: nothing is searched before a record is given (a hint, no list)', (await lk.locator('.lk-cand').count()) === 0 && (await lk.locator('.lk-hint').count()) === 1);

    // every kind of person chip: results, the source row, the bars, the verdict badges, k of n
    for (const label of ['typo', 'married name', 'nickname', 'day / month swapped']) {
        await go(lk, BASE + '/linkage');
        await lk.locator('.lk-examples .chip').filter({ hasText: label }).first().click();
        await lk.waitForSelector('.lk-cand');
        const n = await lk.locator('.lk-cand').count();
        check(`linkage: the chip "${label}" lists candidates with bars per field`, n > 0 && (await lk.locator('.lk-cand').first().locator('.lk-fields-explained li').count()) >= 4, String(n));
        check(`linkage: the chip "${label}" shows the source row, verdict badges and "true duplicates found k of n"`, (await lk.locator('.badge.source').count()) === 1 && (await lk.locator('.badge[class*=verdict-]').count()) === n && /True duplicates found: \d+ of \d+/.test(await lk.locator('.lk-truth').innerText()));
        const sims = await lk.locator('.lk-cand .lk-sim').allInnerTexts();
        const bits = (await lk.locator('.lk-cand .lk-prob').allInnerTexts()).map((t) => parseFloat(t.match(/(-?[\d.]+) bits/)[1]));
        check(`linkage: the chip "${label}" lists the candidates by bits, best first, with the best-match chip on the top one only and the field coverage shown`, bits.length === n && bits.every((v, k) => k === 0 || bits[k - 1] >= v) && (await lk.locator('.badge.best').count()) === 1 && (await lk.locator('.lk-cand').first().locator('.badge.best').count()) === 1 && (await lk.locator('.lk-cov').count()) === n && !(await lk.locator('.lk-prob').allInnerTexts()).some((t) => /100\.00 %/.test(t)), sims.join(',') + ' / ' + bits.join(','));
    }
    await go(lk, BASE + '/linkage?p=company');
    await lk.locator('.lk-examples .chip').filter({ hasText: 'other legal form' }).first().click();
    await lk.waitForSelector('.lk-cand');
    const bands = await lk.locator('.lk-cand .lk-sim').evaluateAll((els) => els.map((e) => [e.className.match(/band-([a-z-]+)/)[1], e.getAttribute('aria-label'), getComputedStyle(e).color]));
    check('linkage: the similarity is a badge with a band class and a band name in its label; the best candidate is in a high band, the worst in the lowest', bands.length > 2 && /dark-green|green/.test(bands[0][0]) && bands.at(-1)[0] === 'red' && /probability/.test(bands[0][1]) && bands.every((b) => b[2] === 'rgb(255, 255, 255)'), JSON.stringify(bands.slice(0, 2)));
    check('linkage: the legend lists the six bands', (await lk.locator('.lk-legend li').count()) === 6);
    for (const w of [480, 560, 640]) {
        await lk.setViewportSize({ width: w, height: 900 });
        check(`linkage: at ${w} px the cards are not cut off`, await lk.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth && [...document.querySelectorAll('.lk-cand, .lk-cand *')].every((e) => e.getBoundingClientRect().right <= document.documentElement.clientWidth + 1)));
    }
    await lk.setViewportSize({ width: 1280, height: 900 });
    for (const theme of ['light', 'dark']) {
        await lk.emulateMedia({ colorScheme: theme });
        const axeB = await new AxeBuilder({ page: lk }).withTags(['wcag2aa']).analyze();
        check(`linkage: no AA contrast violation on the similarity badges (${theme})`, !axeB.violations.some((v) => v.id === 'color-contrast'), axeB.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 80)}`).join(' | '));
    }
    await lk.emulateMedia({ colorScheme: null });
    await go(lk, BASE + '/linkage');
    await lk.locator('.lk-examples .chip').filter({ hasText: 'typo' }).first().click();
    await lk.waitForSelector('.lk-cand');
    const url = new URL(lk.url());
    check('linkage: the address holds the chip and the filled fields only (no default value)', url.searchParams.get('c') === 'hu-typo' && url.searchParams.has('name') && !url.searchParams.has('p') && !url.searchParams.has('view'), lk.url());
    const caption = await lk.locator('.summary .stat-caption').innerText();
    check('linkage: the timing is shown, blocking SQL and scoring, with the candidates scored', /blocking SQL [\d.]+ ms · scoring [\d.]+ ms · \d+ candidates scored/.test(caption), caption);
    const bitsClasses = await lk.locator('.lk-fields-explained li').evaluateAll((els) => els.map((e) => e.className));
    check('linkage: the bars are coloured by sign (green for, red against) and a missing value is grey', bitsClasses.includes('is-pos') && bitsClasses.every((c) => ['is-pos', 'is-neg', 'is-missing', 'is-rule'].includes(c)));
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
    await lk.waitForFunction(() => document.querySelector('#lk-name').value !== '');
    await lk.waitForSelector('.lk-cand');
    check('linkage: the "no match" chip has no source row and no ground truth', (await lk.locator('.badge.source, .badge.truth').count()) === 0 && (await lk.locator('.lk-truth').count()) === 0);
    // the address reproduces the page
    await lk.waitForFunction(() => new URL(location.href).searchParams.get('c') === 'hu-new');
    await go(lk, lk.url());
    check('linkage: a shared address reproduces the page', (await lk.inputValue('#lk-name')) !== '', lk.url() + ' / ' + (await lk.inputValue('#lk-name')));
    await lk.locator('.lk-examples .chip').filter({ hasText: 'typo' }).first().click();
    await lk.waitForSelector('.lk-cand');
    await lk.waitForLoadState('networkidle');
    await lk.waitForTimeout(500); // a pending update of the chip would rewrite the address after the tab's own change
    await lk.locator('label[for=view-sql]').click();
    check('linkage: the SQL tab shows the blocking statement and its plan', (await lk.locator('.panel-sql pre').first().isVisible()) && /SELECT/.test(await lk.locator('.panel-sql pre').first().innerText()) && (await lk.locator('.panel-sql pre').last().innerText()).length > 40 && !(await lk.locator('.panel-results').isVisible()));
    await lk.waitForFunction(() => new URL(location.href).searchParams.get('view') === 'sql');
    check('linkage: the tab is in the address', new URL(lk.url()).searchParams.get('view') === 'sql', lk.url());
    await lk.locator('label[for=view-weights]').click();
    const rowsW = await lk.locator('.lk-weights tbody tr').count();
    check('linkage: the trained weights panel lists m, u and the weight per comparator level, with version, lambda and the training time', rowsW >= 10 && /version \d+, trained \d{4}-\d\d-\d\d .* lambda/.test(await lk.locator('.panel-weights > p').innerText()), String(rowsW));
    await go(lk, BASE + '/linkage?view=clusters');
    check('linkage: a register-wide view hides the lookup form and the tabs', (await lk.locator('.lk-form').isHidden()) && (await lk.locator('.lk-pane > fieldset').isHidden()));
    await lk.waitForSelector('.panel-clusters .lk-hist');
    const cl = await lk.locator('.panel-clusters').innerText();
    check('linkage: the Clusters tab shows the last run (phases, pairs scored, guard cuts), pairwise and B-cubed precision / recall and the two histograms', /pairs scored/.test(cl) && /guard/.test(cl) && /Pairwise/.test(cl) && /B-cubed/.test(cl) && (await lk.locator('.lk-hist li').count()) === 8, cl.slice(0, 200));
    check('linkage: the cluster list has the four chips with counts and pages of clusters', (await lk.locator('.panel-clusters [aria-label="Cluster filter"] .chip').count()) === 4 && (await lk.locator('.lk-cluster').count()) > 0);
    await lk.locator('.lk-c-head').first().click();
    await lk.waitForSelector('.lk-members tbody tr');
    check('linkage: a cluster expands into its members and the address holds it', (await lk.locator('.lk-members tbody tr').count()) >= 2 && new URL(lk.url()).searchParams.has('cl'), lk.url());
    check('linkage: the open cluster has a golden record: a row per field with value, source row, rule and candidates, and four export links', (await lk.locator('.lk-golden-table tbody tr').count()) >= 3 && (await lk.locator('.lk-golden-table tbody tr:first-child td').count()) >= 4 && (await lk.locator('.lk-golden-export a[download]').count()) === 4);
    const gHref = await lk.locator('.lk-golden-export a', { hasText: 'this cluster, CSV' }).getAttribute('href');
    const gCsv = await lk.evaluate(async (h) => { const r = await fetch(h); return { status: r.status, type: r.headers.get('content-type'), disp: r.headers.get('content-disposition'), body: await r.text() }; }, gHref);
    check('linkage: the golden export of one cluster is a CSV attachment with a header and one record', gCsv.status === 200 && /text\/csv/.test(gCsv.type) && /attachment/.test(gCsv.disp) && /^cluster,size,/.test(gCsv.body) && gCsv.body.trim().split('\n').length === 2, gCsv.body.slice(0, 120));
    const gJson = await lk.evaluate(async (h) => { const r = await fetch(h.replace('format=csv', 'format=jsonl')); return { status: r.status, body: await r.text() }; }, gHref);
    check('linkage: the JSONL export of the cluster is one JSON object with the source and rule of each field', gJson.status === 200 && Object.keys(JSON.parse(gJson.body.trim())).some((k) => k.endsWith('_rule')));
    const gAll = await lk.evaluate(async () => { const r = await fetch('/linkage/golden/export?profile=person&format=jsonl'); return { status: r.status, lines: (await r.text()).trim().split('\n').length }; });
    check('linkage: the export of all clusters streams many records', gAll.status === 200 && gAll.lines > 1, String(gAll.lines));
    check('linkage: an unknown profile is refused by the export (404)', (await lk.evaluate(async () => (await fetch('/linkage/golden/export?profile=nope')).status)) === 404);
    check('linkage: the Clear override button exists only for a manual override, and only with DECIDE on', (await lk.locator('.lk-golden-table [data-live-action-param=clearOverride]').count()) === 0);
    await lk.locator('.panel-clusters [aria-label="Cluster filter"] .chip').filter({ hasText: 'wrong merge' }).click();
    await lk.waitForFunction(() => new URL(location.href).searchParams.get('cf') === 'wrong');
    check('linkage: the "wrong merge" chip lists only clusters with more than one entity', (await lk.locator('.lk-c-head .badge', { hasText: 'wrong merge' }).count()) === (await lk.locator('.lk-cluster').count()));
    await go(lk, BASE + '/linkage?view=review');
    await lk.waitForSelector('.panel-review [aria-label="Pairs to review"] .lk-cand');
    check('linkage: the Review tab lists 20 open pairs with a similarity badge and per-field bars', (await lk.locator('.panel-review [aria-label="Pairs to review"] .lk-cand').count()) === 20 && (await lk.locator('.panel-review [aria-label="Pairs to review"] .lk-sim').count()) >= 20 && (await lk.locator('.panel-review .lk-fields-explained li').count()) > 40);
    check('linkage: the Review tab opens with the Bulk decisions panel (before the queue) only with decisions on', (await lk.locator('.panel-review .lk-bulk').count()) === (process.env.DECIDE !== '0' ? 1 : 0) && (process.env.DECIDE === '0' || (await lk.evaluate(() => { const b = document.querySelector('.panel-review .lk-bulk'); const q = document.querySelector('.panel-review [aria-label="Pairs to review"]'); return !!(b && q && (b.compareDocumentPosition(q) & Node.DOCUMENT_POSITION_FOLLOWING)); }))));
    check('linkage: the Active learning panel shows label counts, pairs worth a label and the read-only advice (no refit store/activate)', (await lk.locator('.lk-active [aria-label="Decisions counted as labels"] li').count()) >= 2 && (await lk.locator('.lk-active [aria-label="Pairs most worth a label"] .lk-cand').count()) >= 1 && /Wilson 95/.test(await lk.locator('.lk-active').innerText()) && (await lk.locator('.lk-active [data-live-action-param=decide]').count()) === (process.env.DECIDE !== '0' ? await lk.locator('.lk-active .lk-cand').count() * 2 : 0));
    await lk.locator('.lk-active [data-live-action-param=refitDry]').click();
    await lk.waitForSelector('.lk-active .callout strong:text("Refit, dry run:")');
    check('linkage: the refit check is a dry run (nothing stored or activated)', /dry run|too few labels|worse/.test(await lk.locator('.lk-active .callout').innerText()));
    check('linkage: the decide buttons are there unless DEMO_ALLOW_DECIDE=0 (DECIDE=0 tells the check the stack has them off; the default on loopback is on)', (await lk.locator('.panel-review [aria-label="Pairs to review"] [data-live-action-param=decide]').count()) === (process.env.DECIDE !== '0' ? 40 : 0));
    if (process.env.DECIDE !== '0') {
        const before = await lk.locator('.panel-review [aria-label="Pairs to review"] .lk-cand').first().innerText();
        await lk.locator('.panel-review [aria-label="Pairs to review"] [data-live-action-param=decide]').first().click();
        await lk.waitForFunction((b) => document.querySelector('.panel-review [aria-label="Pairs to review"] .lk-cand')?.innerText !== b, before);
        check('linkage: deciding a pair removes it from the queue', (await lk.locator('.panel-review [aria-label="Pairs to review"] .lk-cand').first().innerText()) !== before);
        // bulk decisions: max-pairs refusal, dry run, apply, undo dry run, undo apply
        const bulk = lk.locator('.lk-bulk');
        const live = async (sel, v) => { await bulk.locator(sel).fill(v); await lk.waitForTimeout(400); };
        check('linkage: the bulk panel has the dry run and a locked apply button', (await bulk.locator('[data-live-action-param=bulkDry]').count()) === 1 && (await bulk.locator('[data-live-action-param=bulkApply]').isDisabled()));
        await bulk.locator('[data-live-action-param=bulkDry]').click();
        await lk.waitForSelector('.lk-bulk .s-error');
        check('linkage: a bulk decision without a probability bound is refused', /probability bound/.test(await bulk.locator('.s-error').innerText()));
        // the dry run is asked for ever lower probability bounds until it selects at least ten review pairs, so the check runs on every data size
        const dry = async (bound, pairs) => {
            await live('[data-model=bulkMin]', bound);
            await live('[data-model=bulkPairs]', pairs);
            await bulk.locator('[data-live-action-param=bulkDry]').click();
            await lk.waitForFunction(() => /review pair/.test(document.querySelector('.lk-bulk .callout')?.innerText ?? ''));
            await lk.waitForTimeout(1200);
            return Number((await bulk.locator('.callout strong').first().evaluate((e) => e.parentElement.innerText)).match(/([\d,]+) review pair/)?.[1].replace(/,/g, ''));
        };
        let bound = '0.999';
        let sel = 0;
        for (bound of ['0.999', '0.99', '0.9', '0.5', '0.2', '0.05', '0.01']) {
            sel = await dry(bound, '1000');
            if (sel >= 10) break;
        }
        if (sel >= 10 && sel <= 1000) {
            const one = await dry(bound, '1');
            check('linkage: above max pairs the dry run says so and the apply button stays locked', one > 1 && /more than max pairs/.test(await bulk.innerText()) && (await bulk.locator('[data-live-action-param=bulkApply]').isDisabled()), `${one} pairs at P >= ${bound}`);
            await dry(bound, '1000');
        }
        if (sel < 10) skip('linkage: bulk dry run, apply and undo', `only ${sel} review pair(s) even with P >= ${bound} on this data size`);
        else if (sel > 1000) skip('linkage: bulk dry run, apply and undo', `${sel} review pairs even with P >= ${bound}: more than the 1000 max pairs`);
        else {
            await lk.waitForFunction(() => !document.querySelector('.lk-bulk [data-live-action-param=bulkApply]').disabled);
            check('linkage: a dry run lists ten pairs and unlocks the apply button', (await bulk.locator('.lk-bulk-sample li').count()) === 10 && /Nothing was changed/.test(await bulk.innerText()), `${sel} pairs at P >= ${bound}`);
            await bulk.locator('[data-live-action-param=bulkApply]').click();
            await lk.waitForSelector('.lk-bulk .callout strong:text("Done:")');
            check('linkage: the apply reports the changed pairs and offers the undo', /changed/.test(await bulk.locator('.callout').innerText()) && (await bulk.locator('[data-live-action-param=bulkUndoDry]').count()) === 1);
            await bulk.locator('[data-live-action-param=bulkUndoDry]').click();
            await lk.waitForSelector('.lk-bulk .callout:has-text("reverted")');
            await lk.waitForFunction(() => !document.querySelector('.lk-bulk [data-live-action-param=bulkUndoApply]').disabled);
            await bulk.locator('[data-live-action-param=bulkUndoApply]').click();
            await lk.waitForSelector('.lk-bulk .callout strong:text("Done:")');
            check('linkage: the undo reverts the last bulk decision (the undo box goes away)', /reverted/.test(await bulk.locator('.callout').innerText()) && (await bulk.locator('.lk-bulk-undo').count()) === 0);
        }
    }
    check('linkage: the legend names the rule lines', /rule:/.test(await lk.locator('.panel-review .legend').innerText()));
    await go(lk, BASE + '/linkage?view=quality');
    await lk.waitForSelector('.panel-quality table');
    check('linkage: the Quality tab shows the threshold sweep with the best-F1 row and the evaluate note', (await lk.locator('.panel-quality tbody tr').count()) >= 5 && (await lk.locator('.panel-quality .badge.best').count()) === 1 && /fuzzphony:linkage:evaluate/.test(await lk.locator('.panel-quality').innerText()));
    await go(lk, BASE + '/linkage?view=privacy');
    await lk.waitForSelector('.panel-privacy .lk-run');
    check('linkage: the Privacy tab has the status strip, the audit log with the chain result and the processing table', /erased keys on the block list/.test(await lk.locator('.panel-privacy').innerText()) && /Hash chain: OK/.test(await lk.locator('[data-testid=chain]').innerText()) && (await lk.locator('[aria-label="What we process"] tbody tr').count()) === 5);
    await lk.locator('.panel-privacy .chip').filter({ hasText: 'clustered row' }).click();
    await lk.waitForSelector('[data-testid=subject]');
    await lk.waitForURL(/pk=/);
    check('linkage: a key chip renders the subject report and the key is in the address', /cluster members/.test(await lk.locator('[data-testid=subject]').innerText()) && new URL(lk.url()).searchParams.has('pk'), lk.url());
    await lk.locator('[data-testid=dry]').click();
    await lk.waitForSelector('[data-testid=dryrun]');
    check('linkage: the dry run shows what would be deleted per table', /would delete \d+ pairs, \d+ review pairs, \d+ decisions/.test(await lk.locator('[data-testid=dryrun]').innerText()));
    check('linkage: the erase button exists unless DEMO_ALLOW_FORGET=0 (FORGET=0 tells the check the stack has it off)', (await lk.locator('[data-testid=erase]').count()) === (process.env.FORGET !== '0' ? 1 : 0));
    if (process.env.FORGET !== '0') {
        await lk.locator('[data-testid=erase]').click();
        await lk.waitForSelector('[data-testid=erasure-done]');
        check('linkage: after the erasure the subject report shows the key as erased, empty, with the chain intact', (await lk.locator('[data-testid=erased]').count()) === 1 && /0\s*scored pairs/.test(await lk.locator('[data-testid=subject]').innerText()) && /Hash chain: OK/.test(await lk.locator('[data-testid=chain]').innerText()));
    }
    await go(lk, BASE + '/linkage');
    await lk.locator('.lk-examples .chip').first().waitFor();
    const hardChips = (await lk.locator('.lk-examples .chip').allInnerTexts()).join('|');
    check('linkage: the hard-case chips are there (second marriage, mother married form, place alias, twins, namesakes)', /second marriage/.test(hardChips) && /twins/.test(hardChips) && /namesakes/.test(hardChips), hardChips);

    // the company profile
    check('linkage: the Hungarian placeholders return with the switch', (await lk.getAttribute('#lk-name', 'placeholder')) === 'Kovács János');
    await go(lk, BASE + '/linkage?p=company&lang=en');
    check('linkage: English company form: EIN and Company number labels, English placeholders', (await lk.locator('label[for=lk-tax_number]').innerText()) === 'EIN' && (await lk.locator('label[for=lk-reg_number]').innerText()) === 'Company number' && (await lk.getAttribute('#lk-name', 'placeholder')) === 'Acme Consulting Ltd');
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

// ---- the tenant sample of the Linkage dropdown (/linkage/security): isolation, the refusals, explain()
{
    const ts = await (await browser.newContext({ bypassCSP })).newPage();
    ts.setDefaultTimeout(15000);
    await go(ts, BASE + '/linkage/security?as=hana&reset=1');
    const hana = await ts.locator('main').innerText();
    check('linkage security: Hana (HR) gets the lookup, the review queue and the other company key as absent, with no row of the other company anywhere', (await ts.locator('[data-testid=isolation]').count()) >= 10 && !/row\(s\) of the other company/.test(hana) && /Cluster of 0, 0 pairs/.test(hana));
    check('linkage security: the granted field is not compared (a probe naming it is refused) and explain() is refused on the tenant-scoped index', (await ts.locator('[data-testid=hidden]').count()) === 1 && (await ts.locator('[data-testid=explain]').innerText()).includes('InvalidConfiguration'));
    await go(ts, BASE + '/linkage/security?as=ada&reset=1');
    check('linkage security: Ada (no ROLE_HR) is refused the subject report of the other company key', /AccessDenied/.test(await ts.locator('main').innerText()));
    await go(ts, BASE + '/linkage/security?as=eve&reset=1');
    check('linkage security: Eve (no ROLE_USER) is refused every call', ((await ts.locator('main').innerText()).match(/AccessDenied/g) ?? []).length >= 5);
    await go(ts, BASE + '/linkage/security?as=bob&reset=1');
    check('linkage security: Bob sees only his own company (Globex)', /Bob works at Globex \(tenant 2\)/.test(await ts.locator('main').innerText()) && (await ts.locator('[data-testid=isolation]').count()) >= 5);
    await ts.context().close();
}

// ---- the Processing page of the Linkage dropdown: rows per profile, training, the dedupe run per phase, the sample, the measured block
{
    const ctx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 900 }, reducedMotion: 'reduce' });
    const pp = await ctx.newPage();
    pp.setDefaultTimeout(15000);
    await go(pp, BASE + '/linkage/processing');
    const text = await pp.locator('main').innerText();
    check('linkage processing: the Processing entry of the Linkage dropdown is the current page', (await pp.locator('.menu-linkage .menu-panel a[aria-current=page]').allTextContents()).map((t) => t.trim()).join() === 'Processing');
    check('linkage processing: both profiles show their rows, the training time with the weights version and the workers of the dedupe', /Person profile/.test(text) && /Company profile/.test(text) && (text.match(/weights version/g) ?? []).length === 2 && (text.match(/training time/g) ?? []).length === 2 && /scored with \d+ workers?/.test(text));
    check('linkage processing: the dedupe run lists keys, candidate pairs, pairs stored, vetoes, review pairs and clusters, and the five phases', ['block keys', 'candidate pairs', 'pairs stored', 'vetoes', 'review pairs', 'clusters'].every((w) => text.includes(w)) && ['keys', 'pairs', 'score', 'cluster', 'swap'].every((ph) => new RegExp('(^|\\n)' + ph + '\\s').test(text)));
    check('linkage processing: a cluster of three rows and the most uncertain review pair are shown as a sample', (await pp.locator('.list .row').count()) >= 10 && /A small sample/.test(text));
    check('linkage processing: the static block says "Measured at 1 million rows" and links the benchmarks', /Measured at 1 million rows/.test(text) && (await pp.locator('a[href$="docs/benchmarks.md#linkage-experimental"]').count()) === 1);
    await ctx.close();
    for (const [w, h] of [[390, 800], [1280, 900]]) {
        const c2 = await browser.newContext({ bypassCSP, viewport: { width: w, height: h } });
        const q = await c2.newPage();
        await go(q, BASE + '/linkage/processing');
        check(`linkage processing: at ${w} px nothing overflows`, await q.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth));
        await c2.close();
    }
    for (const theme of ['light', 'dark']) {
        const c3 = await browser.newContext({ bypassCSP, colorScheme: theme });
        const q = await c3.newPage();
        await go(q, BASE + '/linkage/processing');
        const axe = await new AxeBuilder({ page: q }).withTags(['wcag2a', 'wcag2aa']).analyze();
        check(`linkage processing: no AA contrast violation (${theme})`, !axe.violations.some((v) => v.id === 'color-contrast'), axe.violations.map((v) => v.id).join());
        await c3.close();
    }
}

// ---- Live changes (/linkage/live): a change of a person row, the worker's incremental cycle, the cluster before / after, the membership log
{
    const ctx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 900 } });
    const lv = await ctx.newPage();
    lv.setDefaultTimeout(15000);
    await go(lv, BASE + '/linkage/live');
    const intro = await lv.locator('main').innerText();
    check('linkage live: the Live changes entry of the Linkage dropdown is the current page and the page is marked experimental', (await lv.locator('.menu-linkage .menu-panel a[aria-current=page]').allTextContents()).map((t) => t.trim()).join() === 'Live changes' && (await lv.locator('.badge.experimental').count()) === 1);
    check('linkage live: the text says what it shows, that incremental is experimental and opt-in, the p95, and the batch difference with the drift', /Experimental and opt-in/.test(intro) && /p95/.test(intro) && /Batch versus incremental/.test(intro) && /0\.5 points/.test(intro));
    const form = lv.locator('form[action$="/linkage/live/change"]');
    if ((await form.count()) === 0) {
        console.log('skip linkage live: the form is off (DEMO_ALLOW_LIVE off or no ledger), the page says why');
        check('linkage live: without the form the page says why (off, or no ledger)', /Live changes are off|no incremental ledger/.test(intro));
    } else {
        const chips = lv.locator('a.chip[href*="/linkage/live?row="]');
        if ((await chips.count()) === 0) {
            console.log('skip linkage live: the seeded data has no small cluster to start from (a tiny data set)');
        } else {
            const handled = async () => lv.waitForFunction(() => /Outcome\./.test(document.querySelector('[data-sync-target=panel]')?.innerText ?? ''), null, { timeout: 40000 }).catch(() => console.log('FAIL linkage live: the worker did not handle the change within 40 s (the check after it reads the page as it is)'));
            await chips.first().click();
            await idle(lv);
            const rowId = (new URL(lv.url())).searchParams.get('row');
            check('linkage live: an example opens the edit form of a person of a cluster', Number(rowId) > 0 && /Edit person #/.test(await lv.locator('h2#live-form').innerText()));
            const ids = ['name', 'birth_date', 'birth_place', 'mother_name', 'tax_id'];
            const before = {};
            for (const f of ids) before[f] = await lv.locator('#lc-' + f).inputValue();
            for (const [f, v] of Object.entries({ name: 'Zzyzx Qwertzuiop', birth_date: '1901-01-01', birth_place: 'Nowhere', mother_name: 'Qq Ww', tax_id: '' })) await lv.fill('#lc-' + f, v);
            await lv.locator('button[value=update]').click();
            await idle(lv);
            await handled();
            let panel = await lv.locator('[data-sync-target=panel]').innerText();
            check('linkage live: after an edit the worker handles the event (ledger, backlog, watermark shown) and the outcome names the cluster', /handled/.test(panel) && /events waiting/.test(panel) && /watermark/.test(panel) && /Outcome\./.test(panel) && /Before the change/.test(panel));
            check('linkage live: changing every field makes the row leave its cluster, with the same-cluster before / after comparison', /Left cluster #\d+/.test(panel) && /cluster\s+#\d+/.test(panel.split('Before the change')[1] ?? ''), panel.slice(0, 400));
            await go(lv, BASE + '/linkage/live?row=' + rowId);
            for (const f of ids) await lv.fill('#lc-' + f, before[f]);
            await lv.locator('button[value=update]').click();
            await idle(lv);
            await handled();
            panel = await lv.locator('[data-sync-target=panel]').innerText();
            check('linkage live: putting the fields back returns the row to a cluster (membership log shown)', /Joined cluster #\d+|Moved from|Stayed in|Merged/.test(panel) && /Membership log/.test(panel) && /\bjoin|merge|split|leave|new/i.test(panel), panel.slice(0, 500));
            await go(lv, BASE + '/linkage/live?row=' + rowId);
            await lv.locator('button[value=insert]').click();
            await idle(lv);
            await handled();
            panel = await lv.locator('[data-sync-target=panel]').innerText();
            check('linkage live: a copy of a clustered person joins its cluster', /^insert #\d+/m.test(panel) && /Joined cluster #\d+/.test(panel), panel.slice(0, 500));
            const newId = (panel.match(/insert #(\d+)/) ?? [])[1];
            await go(lv, BASE + '/linkage/live?row=' + newId);
            check('linkage live: a row added here can be deleted, a seeded row cannot', (await lv.locator('button[value=delete]').isEnabled()) && !(await (async () => { await go(lv, BASE + '/linkage/live?row=' + rowId); return lv.locator('button[value=delete]').isEnabled(); })()));
            await go(lv, BASE + '/linkage/live?row=' + newId);
            await lv.locator('button[value=delete]').click();
            await idle(lv);
            await handled();
            panel = await lv.locator('[data-sync-target=panel]').innerText();
            check('linkage live: a delete leaves the cluster and the ledger', /left cluster #\d+|left the register/i.test(panel), panel.slice(0, 400));
        }
    }
    await ctx.close();
    for (const theme of ['light', 'dark']) {
        const c3 = await browser.newContext({ bypassCSP, colorScheme: theme });
        const q = await c3.newPage();
        await go(q, BASE + '/linkage/live');
        const axe = await new AxeBuilder({ page: q }).withTags(['wcag2a', 'wcag2aa']).analyze();
        check(`linkage live: no a11y violation (${theme})`, axe.violations.length === 0, axe.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
        await c3.close();
    }
    const c4 = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 800 } });
    const ph = await c4.newPage();
    await go(ph, BASE + '/linkage/live');
    check('linkage live: at 390 px nothing overflows', await ph.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth));
    await c4.close();
}

// ---- Places (/linkage/places): the place gazetteer listed per locale, edited (DEMO_ALLOW_PLACES), tried with and without, and its honest text
{
    const ctx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 900 } });
    const pl = await ctx.newPage();
    pl.setDefaultTimeout(15000);
    await go(pl, BASE + '/linkage/places?locale=en');
    const txt = await pl.locator('main').innerText();
    check('places: the Places entry of the Linkage dropdown is the current page and the page is marked experimental', (await pl.locator('.menu-linkage .menu-panel a[aria-current=page]').allTextContents()).map((t) => t.trim()).includes('Places') && /Experimental/.test(txt));
    check('places: the page lists the English rows and says the fingerprint changes on an edit and old weights are refused until re-trained, with the retrain command', (await pl.locator('section[aria-labelledby=pl-rows] table tbody tr').count()) > 5 && /fingerprint/.test(txt) && /refused/.test(txt) && /fuzzphony:linkage:train person/.test(txt));
    check('places: the doctor line of the gazetteer is shown', /gazetteer/i.test(await pl.locator('section[aria-labelledby=pl-what]').innerText()));
    await pl.fill('#pl-q', 'wien');
    await pl.locator('form[role=search] button').click();
    await idle(pl);
    check('places: the filter narrows the rows (Wien)', (await pl.locator('section[aria-labelledby=pl-rows] table tbody tr').count()) <= 2 && /Wien/.test(await pl.locator('main').innerText()));
    await go(pl, BASE + '/linkage/places?locale=en&a=Vienna&b=Wien');
    const cmp = await pl.locator('section[aria-labelledby=pl-try] table').innerText();
    check('places: Vienna / Wien is disagree without the gazetteer and exact with it', /Without the gazetteer\s+disagree/.test(cmp) && /With the gazetteer\s+exact/.test(cmp), cmp);
    await go(pl, BASE + '/linkage/places?locale=hu&a=Pozsony&b=Bratislava');
    check('places: Pozsony / Bratislava is exact with the gazetteer (Hungarian)', /With the gazetteer\s+exact/.test(await pl.locator('section[aria-labelledby=pl-try] table').innerText()));
    check('places: the effect on real duplicates lists spellings of one person', (await pl.locator('section[aria-labelledby=pl-effect] table tbody tr').count()) > 0 || /No such pair/.test(await pl.locator('section[aria-labelledby=pl-effect]').innerText()));
    await go(pl, BASE + '/linkage/places?locale=hu');
    if ((await pl.locator('#pf-id').count()) === 0) {
        console.log('skip places edit: the editor is off (DEMO_ALLOW_PLACES off), the page says why');
        check('places: without the editor the page says DEMO_ALLOW_PLACES', /DEMO_ALLOW_PLACES/.test(await pl.locator('main').innerText()));
    } else {
        const rows = await pl.locator('section[aria-labelledby=pl-rows] table tbody tr').count();
        await pl.fill('#pf-id', 'hu:testville');
        await pl.fill('#pf-name', 'Tesztfalva');
        const printBefore = await pl.locator('section[aria-labelledby=pl-what] li:has-text("The fingerprint") code').first().innerText();
        await acted(pl, () => pl.locator('button[value=save]').click());
        check('places: a new row is saved (a toast with Undo), and the fingerprint on the page changed', /Row added/.test(await pl.locator('#toasts').innerText()) && (await pl.locator('#toasts button', { hasText: 'Undo' }).count()) === 1 && (await pl.locator('section[aria-labelledby=pl-what] li:has-text("The fingerprint") code').first().innerText()) !== printBefore);
        await go(pl, BASE + '/linkage/places?locale=hu&q=tesztfalva');
        check('places: the added row is listed', (await pl.locator('section[aria-labelledby=pl-rows] table tbody tr').count()) === 1);
        await pl.locator('section[aria-labelledby=pl-rows] table tbody tr a.chip', { hasText: 'Edit' }).click();
        await idle(pl);
        await pl.fill('#pf-name', 'Tesztfalu');
        await acted(pl, () => pl.locator('button[value=save]').click());
        await go(pl, BASE + '/linkage/places?locale=hu&q=tesztfalu');
        check('places: an edited row shows its new name', (await pl.locator('section[aria-labelledby=pl-rows] table tbody tr').count()) === 1);
        await go(pl, BASE + '/linkage/places?locale=hu&q=tesztfalu');
        await acted(pl, () => pl.locator('section[aria-labelledby=pl-rows] table tbody tr button[value=delete]').click());
        await go(pl, BASE + '/linkage/places?locale=hu&q=teszt');
        check('places: a deleted row is gone', (await pl.locator('section[aria-labelledby=pl-rows] table tbody tr td[colspan]').count()) === 1);
        await go(pl, BASE + '/linkage/places?locale=hu&edit=1');
        await pl.fill('#pf-name', '');
        await pl.evaluate(() => document.querySelector('#pf-name').removeAttribute('required'));
        await acted(pl, () => pl.locator('button[value=save]').click());
        check('places: an invalid row is refused with the reason and nothing is written', /Not saved/.test(await pl.locator('#toasts .toast.is-bad').innerText()));
        await go(pl, BASE + '/linkage/places?locale=hu');
        check('places: the row count is back to what it was', (await pl.locator('section[aria-labelledby=pl-rows] table tbody tr').count()) === Math.min(rows, 40));
        const res = await ctx.request.post(BASE + '/linkage/places/edit', { form: { locale: 'hu', action: 'reset', _token: 'bad' } });
        check('places: a POST without a valid token is refused', res.status() === 403);
    }
    await ctx.close();
    for (const theme of ['light', 'dark']) {
        const c3 = await browser.newContext({ bypassCSP, colorScheme: theme });
        const q = await c3.newPage();
        await go(q, BASE + '/linkage/places?locale=en&a=Vienna&b=Wien');
        const axe = await new AxeBuilder({ page: q }).withTags(['wcag2a', 'wcag2aa']).analyze();
        check(`places: no a11y violation (${theme})`, axe.violations.length === 0, axe.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
        await c3.close();
    }
    const c4 = await browser.newContext({ bypassCSP, viewport: { width: 390, height: 800 } });
    const ph = await c4.newPage();
    await go(ph, BASE + '/linkage/places?locale=en');
    check('places: at 390 px nothing overflows the page (the table scrolls inside its card)', await ph.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth));
    await c4.close();
}


// ---- 1.2.2 enterprise polish: keyboard help, language, saved views and copy link, optimistic edits with undo, retry banner ----------------
{
    const ctx = await browser.newContext({ bypassCSP, viewport: { width: 1280, height: 900 }, permissions: ['clipboard-read', 'clipboard-write'] });
    const pg = await ctx.newPage();
    pg.setDefaultTimeout(15000);
    const axeTags = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'];

    // keyboard help
    await go(pg, BASE + '/');
    await pg.evaluate(() => document.activeElement?.blur());
    await pg.keyboard.press('?');
    await pg.waitForSelector('dialog.help[open]');
    const helpText = await pg.locator('dialog.help').innerText();
    check('help: "?" opens the keyboard help (native dialog) listing /, Ctrl K, ?, the arrows, Home/End, Enter and Esc', ['/', 'Ctrl', 'K', '?', '↑', 'Home', 'End', 'Enter', 'Esc'].every((k) => helpText.includes(k)), helpText.slice(0, 200));
    check('help: the dialog is modal and the focus is inside it', await pg.evaluate(() => document.querySelector('dialog.help').matches(':modal') && document.querySelector('dialog.help').contains(document.activeElement)));
    for (let i = 0; i < 6; i++) {
        await pg.keyboard.press('Tab');
    }
    check('help: Tab stays inside the dialog (focus trap)', await pg.evaluate(() => document.querySelector('dialog.help').contains(document.activeElement)));
    await pg.waitForTimeout(600); // the dialog fades in
    const axeHelp = await new AxeBuilder({ page: pg }).withTags(axeTags).analyze();
    check('help: the open dialog has no axe violation', axeHelp.violations.length === 0, axeHelp.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
    await pg.keyboard.press('Escape');
    check('help: Escape closes it', (await pg.locator('dialog.help[open]').count()) === 0);
    await pg.locator('.footer-tools button', { hasText: 'Keyboard shortcuts' }).click();
    check('help: the footer button opens it too', (await pg.locator('dialog.help[open]').count()) === 1);
    await pg.keyboard.press('Escape');
    await pg.focus('input[type=search]');
    await pg.keyboard.type('?');
    check('help: "?" typed into the search field is text, not the dialog', (await pg.locator('dialog.help[open]').count()) === 0 && (await pg.inputValue('input[type=search]')) === '?');
    await pg.fill('input[type=search]', '');

    // copy link and saved views
    await go(pg, BASE + '/?q=mouse');
    await pg.locator('.footer-tools button', { hasText: 'Copy link' }).click();
    await pg.locator('#toasts .toast').first().waitFor();
    check('views: Copy link puts the address on the clipboard and a toast says so', (await pg.evaluate(() => navigator.clipboard.readText())) === pg.url() && /Link copied/.test(await pg.locator('#toasts').innerText()));
    await pg.waitForTimeout(600);
    const axeToast = await new AxeBuilder({ page: pg }).withTags(axeTags).analyze();
    check('toast: the page with a toast has no axe violation', axeToast.violations.length === 0, axeToast.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
    await pg.evaluate(() => localStorage.removeItem('fuzzphony-views'));
    await go(pg, BASE + '/?q=mouse&category=Computers&stock=in&view=speed');
    const wantedUrl = await pg.evaluate(() => location.pathname + location.search);
    check('views: a search with a category, a stock filter and the Speed view has all of it in the address', /q=mouse/.test(wantedUrl) && /category=Computers/.test(wantedUrl) && /stock=in/.test(wantedUrl) && /view=speed/.test(wantedUrl), wantedUrl);
    await pg.locator('.views-menu summary').click();
    check('views: the menu is empty to begin with', /No saved views/.test(await pg.locator('.views-panel').innerText()));
    await pg.fill('[data-views-field=name]', 'Mouse in stock');
    await pg.locator('.views-panel button', { hasText: 'Save this view' }).click();
    check('views: Save this view lists it', (await pg.locator('.view-row .view-link', { hasText: 'Mouse in stock' }).count()) === 1);
    check('views: the list is in localStorage of this browser, nothing in a cookie', (await pg.evaluate(() => JSON.parse(localStorage.getItem('fuzzphony-views'))[0].url)) === wantedUrl && (await ctx.cookies()).every((c) => !/view/i.test(c.name)));
    await pg.locator('.view-row button', { hasText: 'Rename' }).click();
    await pg.fill('[data-views-field=rename]', 'Mice');
    await pg.keyboard.press('Enter');
    check('views: Rename changes the name', (await pg.locator('.view-row .view-link', { hasText: 'Mice' }).count()) === 1);
    await go(pg, BASE + '/relevance');
    await pg.locator('.views-menu summary').click();
    await pg.locator('.view-row .view-link', { hasText: 'Mice' }).click();
    await idle(pg);
    check('views: a saved view opens the very same address on another page', (await pg.evaluate(() => location.pathname + location.search)) === wantedUrl);
    await pg.locator('.views-menu summary').click();
    await pg.locator('.view-row button', { hasText: 'Delete' }).click();
    check('views: Delete removes it', /No saved views/.test(await pg.locator('.views-panel').innerText()));
    // the state of the other pages is in the address, too
    await go(pg, BASE + '/under-the-hood/analytics?index=catalog&who=anonymous');
    check('views: Analytics keeps its filters in the address (the chips are links)', (await pg.locator('main a[href*="who="]').count()) > 0);
    await go(pg, BASE + '/linkage?view=review&p=person');
    check('views: the Linkage review tab is the address (?view=review)', /view=review/.test(pg.url()));

    // languages
    await go(pg, BASE + '/');
    check('lang: the page is English by default (html lang=en, Search in the menu)', (await pg.getAttribute('html', 'lang')) === 'en' && /Search/.test(await pg.locator('.nav a[aria-current=page]').innerText()));
    await pg.locator('.lang-switch a[lang=hu]').click();
    await idle(pg);
    await pg.waitForFunction(() => document.documentElement.lang === 'hu');
    check('lang: Magyar switches the page in place: html lang=hu, the menu, the title and the filters are Hungarian', /Keresés/.test(await pg.locator('.nav a[aria-current=page]').innerText()) && /termék között/.test(await pg.locator('h1').innerText()) && (await pg.locator('.footer-tools button', { hasText: 'Link másolása' }).count()) === 1);
    check('lang: the choice is in localStorage, not in a cookie', (await pg.evaluate(() => localStorage.getItem('fuzzphony-lang'))) === 'hu' && (await ctx.cookies()).every((c) => !/lang/i.test(c.name)));
    await pg.fill('input[type=search]', 'mouse');
    await pg.waitForSelector('#results .hit-row');
    check('lang: the live results (a fragment) are Hungarian too', /termék/.test(await pg.locator('#results .stat-caption').innerText()));
    await pg.locator('.nav a', { hasText: 'Relevancia' }).click();
    await idle(pg);
    check('lang: the next page (a Turbo visit) is Hungarian without a parameter and says its long prose is English', (await pg.getAttribute('html', 'lang')) === 'hu' && /csak angolul/.test(await pg.locator('.lang-note').innerText()), pg.url());
    await go(pg, BASE + '/');
    check('lang: a fresh load keeps the choice (the head script)', (await pg.getAttribute('html', 'lang')) === 'hu');
    await pg.keyboard.press('Escape');
    await pg.evaluate(() => document.activeElement?.blur());
    await pg.keyboard.press('?');
    check('lang: the keyboard help is Hungarian', /Billentyűparancsok/.test(await pg.locator('dialog.help').innerText()));
    await pg.waitForTimeout(600);
    const axeHu = await new AxeBuilder({ page: pg }).withTags(axeTags).analyze();
    check('lang: the Hungarian page with the help open has no axe violation', axeHu.violations.length === 0, axeHu.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
    await pg.keyboard.press('Escape');
    const browserHu = await ctx.request.get(BASE + '/', { headers: { 'Accept-Language': 'hu-HU,hu;q=0.9' } });
    check('lang: a browser that asks for Hungarian still gets English (the default is English, Hungarian only by choice)', /<html lang="en">/.test(await browserHu.text()));
    const noParam = await ctx.request.get(BASE + '/', { headers: { 'X-Fuzzphony-Lang': 'hu' } });
    check('lang: the saved choice (X-Fuzzphony-Lang) picks the language and the answer varies on it', /<html lang="hu">/.test(await noParam.text()) && /X-Fuzzphony-Lang/i.test(noParam.headers()['vary'] ?? ''));
    const byParam = await ctx.request.get(BASE + '/?hl=en', { headers: { 'X-Fuzzphony-Lang': 'hu' } });
    check('lang: ?hl= wins over the header', /<html lang="en">/.test(await byParam.text()));
    await pg.evaluate(() => localStorage.removeItem('fuzzphony-lang'));
    await go(pg, BASE + '/?hl=en');
    check('lang: back to English', (await pg.getAttribute('html', 'lang')) === 'en');
    await pg.evaluate(() => localStorage.removeItem('fuzzphony-lang'));

    // retry: a visit that fails once is repeated by itself; one that fails twice offers a Retry button
    await go(pg, BASE + '/');
    let failures = 1;
    await pg.route('**/relevance', (route) => (route.request().headers()['x-turbo-request-id'] && failures-- > 0 ? route.abort() : route.continue()));
    await pg.locator('.nav a', { hasText: 'Relevance' }).click();
    await pg.waitForURL('**/relevance');
    await idle(pg);
    check('retry: a GET visit that fails once is repeated once by itself, no banner', /\/relevance/.test(pg.url()) && (await pg.locator('#retry-banner:not([hidden])').count()) === 0);
    await pg.unroute('**/relevance');
    await go(pg, BASE + '/');
    await pg.route('**/under-the-hood/analytics', (route) => (route.request().headers()['x-turbo-request-id'] ? route.abort() : route.continue()));
    await pg.locator('.menu summary', { hasText: 'Under the hood' }).click();
    await pg.locator('.menu-panel a', { hasText: 'Analytics' }).click();
    await pg.locator('#retry-banner:not([hidden])').waitFor();
    check('retry: a visit that fails twice shows a banner with Retry, the page stays', /could not be reached/.test(await pg.locator('#retry-banner').innerText()) && !/analytics/.test(pg.url()));
    await pg.waitForTimeout(600);
    const axeBanner = await new AxeBuilder({ page: pg }).withTags(axeTags).analyze();
    check('retry: the page with the banner has no axe violation', axeBanner.violations.length === 0, axeBanner.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
    await pg.unroute('**/under-the-hood/analytics');
    await pg.locator('#retry-banner button', { hasText: 'Retry' }).click();
    await pg.waitForURL('**/analytics');
    await idle(pg);
    check('retry: Retry loads the page and the banner is gone', (await pg.locator('#retry-banner:not([hidden])').count()) === 0);
    // a form the server cannot answer keeps the input and offers Retry
    await go(pg, BASE + '/under-the-hood/synonyms');
    await pg.route('**/under-the-hood/synonyms?*q=*', (route) => route.fulfill({ status: 503, body: 'down' }));
    await pg.fill('#main input[type=search]', 'television');
    await pg.keyboard.press('Enter');
    await pg.locator('#retry-banner:not([hidden])').waitFor();
    check('retry: a form answered with 503 keeps what was typed and shows the banner', (await pg.inputValue('#main input[type=search]')) === 'television' && /could not answer/.test(await pg.locator('#retry-banner').innerText()));
    await pg.unroute('**/under-the-hood/synonyms?*q=*');
    await pg.locator('#retry-banner button', { hasText: 'Retry' }).click();
    await pg.waitForFunction(() => location.search.includes('q=television'));
    await idle(pg);
    check('retry: Retry sends the form again', /q=television/.test(pg.url()) && (await pg.locator('#retry-banner:not([hidden])').count()) === 0);

    // synonyms: an optimistic save with an undo that puts the old list back
    const synOff = (await pg.locator('textarea[name=body][readonly]').count()) > 0;
    if (synOff) {
        console.log('skip synonyms optimistic: the editor is off');
    } else {
        await go(pg, BASE + '/under-the-hood/synonyms');
        const original = await pg.inputValue('textarea[name=body]');
        await pg.fill('textarea[name=body]', original + '\nflowtest, flowprobe\n');
        await acted(pg, () => pg.locator('.editor button[type=submit]').click());
        check('synonyms: a save is answered by a toast with Undo (no page reload)', /Saved/.test(await pg.locator('#toasts').innerText()) && (await pg.locator('#toasts button', { hasText: 'Undo' }).count()) === 1);
        await pg.locator('#toasts button', { hasText: 'Undo' }).click();
        await pg.locator('#toasts .toast', { hasText: 'Undone' }).waitFor();
        await go(pg, BASE + '/under-the-hood/synonyms');
        check('synonyms: Undo put the old list back (a fresh load shows it)', (await pg.inputValue('textarea[name=body]')) === original);
        await pg.route('**/under-the-hood/synonyms', (route) => (route.request().method() === 'POST' ? route.fulfill({ status: 500, contentType: 'application/json', body: '{"ok":false,"error":"boom"}' }) : route.continue()));
        await pg.fill('textarea[name=body]', original + '\nlost, text\n');
        await acted(pg, () => pg.locator('.editor button[type=submit]').click());
        check('synonyms: a failed save is taken back with the reason and the typed text stays', /boom/.test(await pg.locator('#toasts .toast.is-bad').innerText()) && (await pg.inputValue('textarea[name=body]')).includes('lost, text') && (await pg.locator('.editor button[type=submit]').isEnabled()));
        await pg.unroute('**/under-the-hood/synonyms');
    }

    // places: optimistic add, delete and undo (the stale-form `expect` and the CSRF token travel as before)
    if (process.env.LINKAGE_OFF === undefined && (await pg.request.get(BASE + '/linkage/places?locale=en')).status() === 200) {
        await go(pg, BASE + '/linkage/places?locale=en');
        if ((await pg.locator('#pf-id').count()) === 0) {
            console.log('skip places optimistic: the editor is off');
        } else {
            const rowsBefore = await pg.locator('section[aria-labelledby=pl-rows] table tbody tr').count();
            await pg.fill('#pf-id', 'en:flowville');
            await pg.fill('#pf-name', 'Flowville');
            await pg.route('**/linkage/places/edit', async (route) => { await new Promise((r) => setTimeout(r, 900)); await route.continue(); });
            await pg.locator('button[value=save]').click();
            await pg.waitForTimeout(250);
            check('places: an added row is on the page at once, before the server has answered', (await pg.locator('section[aria-labelledby=pl-rows] tr.is-pending', { hasText: 'Flowville' }).count()) === 1);
            await pg.locator('#toasts .toast').first().waitFor();
            await pg.unroute('**/linkage/places/edit');
            await idle(pg);
            await go(pg, BASE + '/linkage/places?locale=en&q=flowville');
            check('places: the added row is really there', (await pg.locator('section[aria-labelledby=pl-rows] table tbody tr a.chip', { hasText: 'Edit' }).count()) === 1);
            await go(pg, BASE + '/linkage/places?locale=en&q=flowville');
            await pg.route('**/linkage/places/edit', async (route) => { await new Promise((r) => setTimeout(r, 900)); await route.continue(); });
            await pg.evaluate(() => document.querySelector('#toasts')?.replaceChildren());
            await pg.locator('section[aria-labelledby=pl-rows] table tbody tr button[value=delete]').click();
            await pg.waitForTimeout(250);
            check('places: a deleted row disappears at once', (await pg.locator('section[aria-labelledby=pl-rows] table tbody tr:visible').count()) === 0);
            await pg.locator('#toasts .toast', { hasText: 'Row deleted' }).waitFor();
            await pg.unroute('**/linkage/places/edit');
            check('places: the delete says "Row deleted" with an Undo', (await pg.locator('#toasts button', { hasText: 'Undo' }).count()) === 1);
            await pg.locator('#toasts button', { hasText: 'Undo' }).click();
            await pg.locator('#toasts .toast', { hasText: 'Undone' }).waitFor();
            await idle(pg);
            await go(pg, BASE + '/linkage/places?locale=en&q=flowville');
            check('places: Undo of a delete brings the row back', (await pg.locator('section[aria-labelledby=pl-rows] table tbody tr a.chip', { hasText: 'Edit' }).count()) === 1);
            // a failed delete is rolled back
            await pg.route('**/linkage/places/edit', (route) => route.fulfill({ status: 500, contentType: 'application/json', body: '{"ok":false,"error":"disk full"}' }));
            await pg.evaluate(() => document.querySelector('#toasts')?.replaceChildren());
            await pg.locator('section[aria-labelledby=pl-rows] table tbody tr button[value=delete]').click();
            await pg.locator('#toasts .toast.is-bad').waitFor();
            check('places: a failed delete puts the row back and says why', (await pg.locator('section[aria-labelledby=pl-rows] table tbody tr:visible').count()) === 1 && /disk full/.test(await pg.locator('#toasts').innerText()));
            await pg.unroute('**/linkage/places/edit');
            // clean up the probe row, and undo the add of a second probe
            await pg.evaluate(() => document.querySelector('#toasts')?.replaceChildren());
            await pg.locator('section[aria-labelledby=pl-rows] table tbody tr button[value=delete]').click();
            await pg.locator('#toasts .toast', { hasText: 'Row deleted' }).waitFor();
            await go(pg, BASE + '/linkage/places?locale=en');
            await pg.fill('#pf-id', 'en:flowville2');
            await pg.fill('#pf-name', 'Flowville Two');
            await acted(pg, () => pg.locator('button[value=save]').click());
            await pg.locator('#toasts button', { hasText: 'Undo' }).click();
            await pg.locator('#toasts .toast', { hasText: 'Undone' }).waitFor();
            await go(pg, BASE + '/linkage/places?locale=en');
            check('places: Undo of an add removes the row again (the same number of rows as before)', (await pg.locator('section[aria-labelledby=pl-rows] table tbody tr').count()) === rowsBefore);
            const axePl = await new AxeBuilder({ page: pg }).withTags(axeTags).analyze();
            check('places: no axe violation with the optimistic controls', axePl.violations.length === 0, axePl.violations.map((v) => `${v.id}: ${v.nodes[0].html.slice(0, 100)}`).join(' | '));
        }
    }

    // saved views: a generated name, never an overwrite, tooltips; the toast never covers the footer; the menu never wraps (en and hu, three widths)
    await go(pg, BASE + '/?q=tv&category=Computers');
    await pg.evaluate(() => localStorage.removeItem('fuzzphony-views'));
    await pg.locator('.views-menu summary').click();
    await pg.locator('.views-panel button', { hasText: 'Save this view' }).click();
    await pg.locator('.views-panel button', { hasText: 'Save this view' }).click();
    const names = await pg.locator('.view-row .view-link').allInnerTexts();
    check('views: two saves with an empty name keep both, with a readable generated name and (2)', names.length === 2 && names[0].length > 0 && names[0].length <= 40 && /Search: tv, category Computers/.test(names[1]) && /\(2\)$/.test(names[0]), JSON.stringify(names));
    await pg.fill('[data-views-field=name]', 'Same');
    await pg.locator('.views-panel button', { hasText: 'Save this view' }).click();
    await pg.fill('[data-views-field=name]', 'Same');
    await pg.locator('.views-panel button', { hasText: 'Save this view' }).click();
    check('views: a name that exists is never overwritten (Same, Same (2))', (await pg.locator('.view-row .view-link', { hasText: /^Same( \(2\))?$/ }).count()) === 2);
    check('views: the menu has a help line, and the buttons have tooltips', /in this browser only/.test(await pg.locator('.views-help').innerText()) && !!(await pg.locator('.views-panel button.primary').getAttribute('title')) && !!(await pg.locator('.view-row button').first().getAttribute('title')) && !!(await pg.locator('.footer-tools button').first().getAttribute('title')));
    await pg.locator('.footer-tools button').first().click();
    const toastBox = await pg.locator('#toasts .toast').first().boundingBox();
    const footBox = await pg.locator('.footer-tools').boundingBox();
    check('toast: it sits under the toolbar and does not cover the footer tools (1280 px)', !!toastBox && !!footBox && (toastBox.y + toastBox.height <= footBox.y || toastBox.y >= footBox.y + footBox.height));
    await pg.evaluate(() => localStorage.removeItem('fuzzphony-views'));
    for (const lang of ['en', 'hu']) {
        for (const width of [1280, 1024, 768]) {
            await pg.setViewportSize({ width, height: 800 });
            await go(pg, BASE + '/?hl=' + lang);
            const rows = await pg.evaluate(() => [...document.querySelectorAll('.nav > a, .nav > .menu > summary')].map((e) => Math.round(e.getBoundingClientRect().height)));
            check(`menu (${lang}, ${width} px): no item is taller than the others (nothing wraps) and the page does not scroll sideways`, rows.length >= 6 && Math.max(...rows) === Math.min(...rows) && (await pg.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)), JSON.stringify(rows));
            await pg.locator('.menu summary').first().click();
            const panel = await pg.evaluate(() => [...document.querySelectorAll('.menu[open] .menu-panel a')].map((e) => Math.round(e.getBoundingClientRect().height)));
            check(`menu (${lang}, ${width} px): the dropdown items are one line each`, panel.length > 0 && Math.max(...panel) === Math.min(...panel), JSON.stringify(panel));
            await pg.keyboard.press('Escape');
        }
    }
    await pg.setViewportSize({ width: 375, height: 800 });
    await go(pg, BASE + '/?q=mouse&hl=en');
    await pg.locator('.footer-tools button').first().click();
    const phoneToast = await pg.locator('#toasts .toast').first().boundingBox();
    const phoneFoot = await pg.locator('.footer-tools').boundingBox();
    check('toast: at 375 px it does not cover the footer tools either', !!phoneToast && !!phoneFoot && (phoneToast.y + phoneToast.height <= phoneFoot.y || phoneToast.y >= phoneFoot.y + phoneFoot.height));
    await pg.setViewportSize({ width: 1280, height: 900 });
    await pg.evaluate(() => localStorage.removeItem('fuzzphony-lang'));
    await ctx.close();
}

await browser.close();
const failed = results.filter((ok) => !ok).length;
console.log(failed === 0 ? `all ${results.length} checks passed` : `${failed} of ${results.length} checks failed`);
process.exit(failed === 0 ? 0 : 1);
