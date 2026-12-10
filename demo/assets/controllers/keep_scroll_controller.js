import { Controller } from '@hotwired/stimulus';

/**
 * A form or link that reloads the same page keeps the reader where they are: the scroll position is saved when it is used and put back
 * once the page has loaded again (no anchor, no jump to the top or to somewhere else). Only the same path is restored.
 */
const KEY = 'keep-scroll';

export default class extends Controller {
    connect() {
        const saved = sessionStorage.getItem(KEY);
        if (saved === null) {
            return;
        }
        sessionStorage.removeItem(KEY);
        const [path, y] = JSON.parse(saved);
        if (path === location.pathname) {
            history.scrollRestoration = 'manual';
            window.scrollTo(0, y);
        }
    }

    save() {
        sessionStorage.setItem(KEY, JSON.stringify([location.pathname, window.scrollY]));
    }
}
