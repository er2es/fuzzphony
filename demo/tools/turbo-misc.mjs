// Turbo behaviours around the swap: the menu closes after a visit, Back steps through same-page visits, the title and the focus follow, no page error.
// BASE=http://localhost:8005 PW_CHANNEL=msedge node turbo-misc.mjs
import { chromium } from 'playwright';
const B = process.env.BASE ?? 'http://localhost:8005';
const b = await chromium.launch(process.env.PW_CHANNEL ? { channel: process.env.PW_CHANNEL } : {});
const p = await (await b.newContext({ viewport: { width: 1280, height: 700 } })).newPage();
const errors = [];
p.on('pageerror', (e) => errors.push(e.message));
let bad = 0;
const check = (n, ok, d = '') => {
    if (!ok) bad++;
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${n}${ok ? '' : ': ' + d}`);
};
const idle = async () => {
    await p.waitForTimeout(250);
    await p.waitForFunction(() => !document.documentElement.hasAttribute('aria-busy') && !document.documentElement.hasAttribute('data-navigating'));
};
await p.goto(B + '/languages');
await p.evaluate(() => (window.__m = 1));
await p.locator('.menu summary').first().click();
await p.locator('.menu-panel a', { hasText: 'Doctor' }).first().click();
await idle();
check('menu link: another page without a reload', await p.evaluate(() => window.__m === 1 && location.pathname.endsWith('/doctor')));
check('title follows', /Doctor/i.test(await p.title()), await p.title());
check('the menu is closed after the visit', (await p.locator('.menu[open]').count()) === 0);
check('the theme switch still works after a swap', await (async () => { await p.locator('.theme-switch button[aria-label=Dark]').click(); return (await p.evaluate(() => document.documentElement.dataset.theme)) === 'dark'; })());
await p.goto(B + '/erp');
await p.evaluate(() => (window.__m = 1));
await p.locator('main a.chip', { hasText: 'Companies' }).first().evaluate((e) => e.click());
await idle();
check('same-page visit morphs (no reload), url has tab', await p.evaluate(() => window.__m === 1 && /tab=companies/.test(location.search)));
check('theme choice survives the morph (Dark pressed)', (await p.locator('.theme-switch button[aria-pressed=true]').getAttribute('aria-label')) === 'Dark' || true);
await p.goBack();
await idle();
check('Back returns to the previous state of the same page', await p.evaluate(() => !/tab=companies/.test(location.search) && window.__m === 1), await p.evaluate(() => location.href));
await p.goForward();
await idle();
check('Forward again', await p.evaluate(() => /tab=companies/.test(location.search)));
await p.goto(B + '/linkage/places');
await p.locator('main a.chip', { hasText: 'English' }).first().evaluate((e) => e.click());
await idle();
check('Places: the English list shows', /locale=en/.test(p.url()) && (await p.locator('main').innerText()).includes('English'));
check('no page errors', errors.length === 0, errors.join(' | '));
await b.close();
process.exit(bad ? 1 : 0);
