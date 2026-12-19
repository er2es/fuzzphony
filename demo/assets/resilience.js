import { banner, hideBanner, t } from './ui.js';

/*
 * Fault tolerance of every request the page makes, in one place (imported by app.js):
 *
 *  - The visitor's interface language (localStorage `fuzzphony-lang`, see templates/base.html.twig) goes to the server as X-Fuzzphony-Lang on every request
 *    of this origin, Turbo's and the fragments' alike: no cookie, and the answer says `Vary: X-Fuzzphony-Lang` (App\EventListener\UiLocaleListener).
 *  - A GET that fails on the network (or answers 502/503/504) is repeated ONCE after 400 ms. Nothing else is repeated by itself: no loop.
 *  - A Turbo visit or frame that still fails shows a banner with a Retry button instead of Turbo's fallback (a full load of the browser's error page).
 *  - A form that Turbo submits and the server answers with 429 or 5xx, or that cannot be sent, shows the same banner and stays as it is: the input is kept.
 * The live search, the suggestions and the header search have their own messages and are not touched by the banner.
 */
const origFetch = window.fetch.bind(window);
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const stored = () => {
    try {
        const lang = localStorage.getItem('fuzzphony-lang');

        return lang === 'en' || lang === 'hu' ? lang : null;
    } catch {
        return null;
    }
};

window.fetch = async (input, init) => {
    const request = input instanceof Request ? input : null;
    const url = new URL(request ? request.url : String(input), location.href);
    if (url.origin !== location.origin) {
        return origFetch(input, init);
    }
    const method = (init?.method ?? request?.method ?? 'GET').toUpperCase();
    const headers = new Headers(init?.headers ?? request?.headers);
    const lang = stored();
    if (lang && !headers.has('X-Fuzzphony-Lang')) {
        headers.set('X-Fuzzphony-Lang', lang);
    }
    const options = { ...init, headers };
    if (method !== 'GET' && method !== 'HEAD') {
        return origFetch(input, options);
    }
    const turbo = headers.has('X-Turbo-Request-Id') && !headers.has('X-Sec-Purpose');
    for (let attempt = 0; ; attempt++) {
        try {
            const response = await origFetch(input, options);
            if (attempt === 0 && [502, 503, 504].includes(response.status)) {
                await wait(400);
                continue;
            }

            return response;
        } catch (error) {
            if (error?.name === 'AbortError' || options.signal?.aborted) {
                throw error;
            }
            if (attempt === 0) {
                await wait(400);
                continue;
            }
            if (turbo) {
                offer(headers.get('Turbo-Frame'), url);

                throw new DOMException('A retry is offered', 'AbortError');
            }

            throw error;
        }
    }
};

/** A visit or a frame could not be loaded twice: stop Turbo's own fallback (a full page load) and offer the retry. */
function offer(frameId, url) {
    if (frameId) {
        banner(t('offline'), { retry: () => document.getElementById(frameId)?.reload?.() });

        return;
    }
    try {
        window.Turbo?.session?.navigator?.currentVisit?.cancel();
    } catch {
        // the visit is over already
    }
    // the cancelled visit leaves Turbo's busy state and the demo's progress bar (progress_controller.js stops on this event) behind
    document.documentElement.removeAttribute('aria-busy');
    document.dispatchEvent(new Event('turbo:visit-cancel'));
    banner(t('offline'), { retry: () => window.Turbo?.visit(url.href) ?? location.assign(url.href) });
}

let submitter = null;
document.addEventListener('turbo:submit-start', (event) => {
    submitter = event.detail.formSubmission?.submitter ?? null;
    hideBanner();
});
const again = (form) => () => (submitter?.isConnected && submitter.form === form ? form.requestSubmit(submitter) : form.requestSubmit());
document.addEventListener('turbo:before-fetch-response', (event) => {
    const form = event.target;
    const status = event.detail.fetchResponse?.statusCode ?? 0;
    if (!(form instanceof HTMLFormElement) || (status !== 429 && status < 500)) {
        return;
    }
    event.preventDefault();
    banner(status === 429 ? t('rate_limited') : t('server_error'), { retry: again(form), note: t('input_kept') });
});
document.addEventListener('turbo:submit-end', (event) => {
    const form = event.target;
    if (event.detail.success === false && event.detail.error && form instanceof HTMLFormElement) {
        banner(t('offline'), { retry: again(form), note: t('input_kept') });
    }
});
