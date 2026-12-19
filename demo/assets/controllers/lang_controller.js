import { Controller } from '@hotwired/stimulus';

/**
 * The interface language switch of the footer. The choice is kept in localStorage (`fuzzphony-lang`), never in a cookie; assets/resilience.js sends it as
 * the X-Fuzzphony-Lang header with every request and the head script of base.html.twig applies it to a first full load. The links also work without JavaScript
 * (`?hl=hu` for that page). The page is fetched again in place (Turbo visit, replace), so the scroll position and the form input of the page stay.
 */
export default class extends Controller {
    choose(event) {
        const code = event.params.code;
        if (code !== 'en' && code !== 'hu') {
            return;
        }
        event.preventDefault();
        try {
            localStorage.setItem('fuzzphony-lang', code);
        } catch {
            // private mode: the choice lasts for this page's links only
        }
        const url = new URL(location.href);
        url.searchParams.delete('hl');
        window.Turbo ? window.Turbo.visit(url.href, { action: 'replace' }) : location.assign(url.href);
    }
}
