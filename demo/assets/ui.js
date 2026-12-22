/*
 * Small shared pieces of the interface that outlive a page: the strings the scripts show (the page hands them over as JSON in
 * <body data-i18n>, in the visitor's language), the toast (a message, optionally with one action such as Undo) and the retry banner.
 * Both live in elements of base.html.twig that Turbo keeps across visits (data-turbo-permanent). Text is always set with textContent.
 */
export const t = (key, params = {}) => {
    let strings = {};
    try {
        strings = JSON.parse(document.body.dataset.i18n || '{}');
    } catch {
        strings = {};
    }
    let text = strings[key] ?? key;
    for (const [name, value] of Object.entries(params)) {
        text = text.replaceAll('%' + name + '%', String(value));
    }

    return text;
};

const make = (tag, className, text) => {
    const el = document.createElement(tag);
    if (className) {
        el.className = className;
    }
    if (text !== undefined) {
        el.textContent = text;
    }

    return el;
};

/** An icon of the page's sprite (templates/_sprite.html.twig). */
const icon = (id, cls = '') => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', ('icon ' + cls).trim());
    svg.setAttribute('aria-hidden', 'true');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', '#' + id);
    svg.append(use);

    return svg;
};

/** Shows a message for `timeout` ms (default 8 s; hovering or focusing it pauses the clock). `action` is {label, run}: one button, e.g. Undo. kind: ok | bad */
export function toast(message, { action = null, timeout = 8000, kind = 'ok' } = {}) {
    const host = document.getElementById('toasts');
    if (!host) {
        return () => {};
    }
    const el = make('div', 'toast is-' + kind);
    el.setAttribute('role', kind === 'bad' ? 'alert' : 'status');
    el.append(icon(kind === 'bad' ? 'i-info' : 'i-check', 'toast-icon'), make('span', 'toast-text', message));
    let timer = null;
    const close = () => {
        clearTimeout(timer);
        el.remove();
    };
    // the hairline under the toast runs as long as the clock (a CSS animation; its length is set through the CSSOM, so there is no style attribute and the CSP stays strict)
    el.style.setProperty('--toast-ms', timeout + 'ms');
    const start = () => {
        clearTimeout(timer);
        timer = setTimeout(close, timeout);
        el.classList.remove('is-timing');
        void el.offsetWidth;
        el.classList.add('is-timing');
    };
    const pause = () => {
        clearTimeout(timer);
        el.classList.remove('is-timing');
    };
    if (action) {
        const button = make('button', 'toast-action', action.label);
        button.type = 'button';
        button.addEventListener('click', () => {
            close();
            action.run();
        });
        el.append(button);
    }
    const dismiss = make('button', 'toast-x');
    dismiss.append(icon('i-clear'));
    dismiss.type = 'button';
    dismiss.setAttribute('aria-label', t('dismiss'));
    dismiss.addEventListener('click', close);
    el.append(dismiss);
    el.addEventListener('mouseenter', pause);
    el.addEventListener('focusin', pause);
    el.addEventListener('mouseleave', start);
    el.addEventListener('focusout', start);
    host.append(el);
    start();

    return close;
}

/** The retry banner: what failed (message), what is kept (the second line, optional) and a Retry button that runs `retry` once. */
export function banner(message, { retry, note = '' }) {
    const host = document.getElementById('retry-banner');
    if (!host) {
        return;
    }
    host.replaceChildren();
    const text = make('p', 'retry-text');
    text.append(make('strong', '', message));
    if (note) {
        text.append(' ', note);
    }
    const again = make('button', 'small primary', t('retry'));
    again.type = 'button';
    again.addEventListener('click', () => {
        hideBanner();
        retry();
    });
    const dismiss = make('button', 'small', t('dismiss'));
    dismiss.type = 'button';
    dismiss.addEventListener('click', hideBanner);
    host.append(text, again, dismiss);
    host.hidden = false;
}

export function hideBanner() {
    const host = document.getElementById('retry-banner');
    if (host) {
        host.hidden = true;
        host.replaceChildren();
    }
}
