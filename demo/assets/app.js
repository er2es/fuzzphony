import './bootstrap.js';
import './styles/app.css';
import './resilience.js';

/*
 * Turbo Drive (symfony/ux-turbo, started by assets/controllers.json) turns every link and form of the demo into a fetch whose answer is swapped
 * into the page: no full reload. Without JavaScript the same links and forms are plain requests.
 *
 * A visit that stays on the same page (a filter, a page of results, a tab, an example chip, a form that comes back here) is a page refresh:
 * Turbo morphs the new page into the old one and keeps the scroll position and the focus (the two <meta> tags of base.html.twig). Turbo refreshes
 * only on a "replace" visit, so a link or GET form of the same path is made one here, after a copy of the current history entry has been pushed
 * (Back still steps through the filters). A POST form that comes back to the page says so itself: data-turbo-action="replace".
 *
 * Out of Turbo (data-turbo="false"): the file downloads. The "demo is starting" stand-in asks for a full load itself (turbo-visit-control=reload).
 */
const samePage = (url) => url.origin === location.origin && url.pathname === location.pathname && url.hash === '';
const replace = (element) => {
    element.setAttribute('data-turbo-action', 'replace');
    history.pushState(history.state, '', location.href);
};

document.addEventListener('click', (e) => {
    const a = e.target instanceof Element ? e.target.closest('a[href]') : null;
    if (a === null || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.hasAttribute('download') || (a.target !== '' && a.target !== '_self') || a.closest('[data-turbo="false"]')) {
        return;
    }
    if (samePage(new URL(a.href, location.href)) && !a.hasAttribute('data-turbo-action')) {
        replace(a);
    }
});
// A refresh of this page must not jump to the search field: Turbo, like a page load, focuses the first [autofocus] after a render and the field
// is at the top. Another page keeps its autofocus.
document.addEventListener('turbo:before-render', (e) => {
    if (e.detail.newBody && e.detail.renderMethod === 'morph') {
        e.detail.newBody.querySelectorAll('[autofocus]').forEach((el) => el.removeAttribute('autofocus'));
    }
});
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement) || e.defaultPrevented || form.closest('[data-turbo="false"]') || form.closest('[data-controller~="live"]')) {
        return;
    }
    const post = (form.method || 'get').toLowerCase() === 'post';
    if (post ? form.getAttribute('data-turbo-action') === 'replace' : samePage(new URL(form.getAttribute('action') || location.href, location.href)) && !form.hasAttribute('data-turbo-action')) {
        replace(form);
    }
});
