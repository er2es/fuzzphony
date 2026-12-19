// The page list shared by axe.mjs and visual.mjs. `open` is an action taken after the load: 'shortcuts' (the keyboard help dialog), 'menu' (the "Under the hood" menu).
// `hl` is added as the interface language (UiLocale: the hl query parameter).
export const pages = [
    { name: 'home', path: '/' },
    { name: 'home-query', path: '/?q=mouse' },
    { name: 'home-rescue', path: '/?q=mpuse' },
    { name: 'home-empty', path: '/?q=zzzzqqqq' },
    { name: 'relevance', path: '/relevance?q=tv' },
    { name: 'languages', path: '/languages?lang=hu&q=tv' },
    { name: 'erp', path: '/erp?tab=people&q=kovacs+budapest' },
    { name: 'erp-companies', path: '/erp?tab=companies&q=10079190-1-12' },
    { name: 'erp-orders', path: '/erp?tab=orders&q=ORD-2025' },
    { name: 'erp-combined', path: '/erp?tab=combined&q=kovacs' },
    { name: 'erp-sync', path: '/erp?tab=sync' },
    { name: 'erp-detail', path: '/erp/people/1' },
    { name: 'tune', path: '/tune?q=mouse' },
    { name: 'wizard', path: '/under-the-hood/wizard' },
    { name: 'benchmark', path: '/under-the-hood/benchmark' },
    { name: 'doctor', path: '/under-the-hood/doctor' },
    { name: 'observability', path: '/under-the-hood/observability' },
    { name: 'synonyms', path: '/under-the-hood/synonyms' },
    { name: 'analytics', path: '/under-the-hood/analytics' },
    { name: 'security', path: '/under-the-hood/security?q=salary' },
    { name: 'security-limited', path: '/under-the-hood/security?as=ada&q=menu', before: ['reset=1', 'q=menu', 'q=menu', 'q=menu', 'q=menu', 'q=menu'].map((x) => `/under-the-hood/security?as=ada&${x}`) },
    { name: 'styleguide', path: '/styleguide' },
    { name: 'linkage', path: '/linkage' },
    { name: 'linkage-clusters', path: '/linkage?view=clusters' },
    { name: 'linkage-review', path: '/linkage?view=review' },
    { name: 'linkage-quality', path: '/linkage?view=quality' },
    { name: 'linkage-privacy', path: '/linkage?view=privacy' },
    { name: 'linkage-live', path: '/linkage/live' },
    { name: 'linkage-processing', path: '/linkage/processing' },
    { name: 'linkage-places', path: '/linkage/places' },
    { name: 'linkage-security', path: '/linkage/security' },
    // error states
    { name: 'error-404', path: '/no-such-page', status: 404 },
    { name: 'error-404-record', path: '/erp/people/99999999', status: 404 },
    // open overlays
    { name: 'shortcuts', path: '/', open: 'shortcuts' },
    { name: 'menu-open', path: '/', open: 'menu' },
];

/** Add the interface language to a path. */
export const withLang = (path, hl) => path + (path.includes('?') ? '&' : '?') + 'hl=' + hl;

/** Load a page like a visitor: settle Turbo frames, then take the overlay action. Returns the response status. */
export const visit = async (p, base, page, hl) => {
    for (const before of page.before ?? []) await p.request.get(base + withLang(before, hl), { timeout: 15000 });
    const target = base + withLang(page.path, hl);
    const res = await p.goto(target, { waitUntil: 'load', timeout: 20000 }).catch(() => p.goto(target, { waitUntil: 'load', timeout: 40000 }));
    await p.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {});
    await p.waitForFunction(() => ![...document.querySelectorAll('turbo-frame[loading=lazy][src]')].some((f) => !f.hasAttribute('complete')), null, { timeout: 15000 }).catch(() => {});
    if (page.open === 'shortcuts') {
        await p.evaluate(() => document.activeElement?.blur());
        await p.keyboard.press('Shift+Slash');
        await p.waitForSelector('dialog.help[open]');
    } else if (page.open === 'menu') {
        await p.click('details.menu > summary');
        await p.waitForSelector('details.menu[open] .menu-panel a');
    }
    await p.waitForTimeout(400);
    return res?.status();
};
