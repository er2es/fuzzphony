import './bootstrap.js';
import './styles/app.css';

/*
 * Navigation that stays on the same page (a filter, a page of results, a tab, an example chip, a form that comes back here) keeps the reader
 * where they are: the scroll position is saved when the link or form is used and put back after the load. Another page starts at the top.
 * Opt out with data-top on the link or form.
 */
const KEEP = 'keep-scroll';
const save = () => sessionStorage.setItem(KEEP, JSON.stringify([location.pathname, window.scrollY]));
document.addEventListener('click', (e) => {
    const a = e.target instanceof Element ? e.target.closest('a[href]') : null;
    if (a === null || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || (a.target !== '' && a.target !== '_self') || a.hasAttribute('download') || a.hasAttribute('data-top')) {
        return;
    }
    const url = new URL(a.href, location.href);
    if (url.origin === location.origin && url.pathname === location.pathname && url.hash === '') {
        save();
    }
});
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement) || e.defaultPrevented || form.hasAttribute('data-top')) {
        return;
    }
    const url = new URL(form.getAttribute('action') || location.href, location.href);
    // a form that comes back to this page (GET filters, a POST that redirects here is saved by the page's own data-controller)
    if (url.origin === location.origin && url.pathname === location.pathname && (form.method || 'get').toLowerCase() === 'get') {
        save();
    }
});
const saved = sessionStorage.getItem(KEEP);
if (saved !== null) {
    sessionStorage.removeItem(KEEP);
    const [path, y] = JSON.parse(saved);
    if (path === location.pathname) {
        history.scrollRestoration = 'manual';
        addEventListener('DOMContentLoaded', () => window.scrollTo(0, y), { once: true });
        addEventListener('load', () => window.scrollTo(0, y), { once: true });
    }
}
