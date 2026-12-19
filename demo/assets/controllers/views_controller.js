import { Controller } from '@hotwired/stimulus';
import { t, toast } from '../ui.js';

/**
 * Shareable and saved views. Every filter, facet and tab of Search, Linkage, Places and Analytics is in the address, so the address IS the view:
 *  - "Copy link" puts it on the clipboard (the Clipboard API, a selected hidden field as the fallback);
 *  - "Views" keeps named addresses of this browser (localStorage `fuzzphony-views`, path + query of this origin only): list, rename, delete.
 * Nothing goes to the server and no cookie is set.
 */
const KEY = 'fuzzphony-views';
const MAX = 30;

const read = () => {
    try {
        const list = JSON.parse(localStorage.getItem(KEY) || '[]');

        return Array.isArray(list) ? list.filter((v) => v && typeof v.id === 'string' && typeof v.name === 'string' && typeof v.url === 'string' && v.url.startsWith('/') && !v.url.startsWith('//')) : [];
    } catch {
        return [];
    }
};
const write = (list) => {
    try {
        localStorage.setItem(KEY, JSON.stringify(list.slice(0, MAX)));
    } catch {
        // storage is full or off: the list stays as it was
    }
};
const el = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text !== undefined) {
        node.textContent = text;
    }

    return node;
};

export default class extends Controller {
    static targets = ['list', 'menu'];

    connect() {
        this.renaming = null;
        this.render();
        this.onStore = () => this.render();
        window.addEventListener('storage', this.onStore); // another tab changed the list
    }

    disconnect() {
        window.removeEventListener('storage', this.onStore);
    }

    async copy() {
        const url = location.href;
        try {
            await navigator.clipboard.writeText(url);
            toast(t('copied'));
        } catch {
            const field = el('input', 'sr-only');
            field.value = url;
            field.setAttribute('aria-hidden', 'true');
            document.body.append(field);
            field.select();
            let ok = false;
            try {
                ok = document.execCommand('copy');
            } catch {
                ok = false;
            }
            field.remove();
            toast(t(ok ? 'copied' : 'copy_failed'), { kind: ok ? 'ok' : 'bad' });
        }
    }

    /** The menu shows the list when it opens (the toggle event comes after the click that opened it: a rename already started is not redrawn away). */
    toggled(event) {
        if (!event.target.open) {
            this.renaming = null;
        } else if (this.renaming === null) {
            this.render();
        }
    }

    // The handlers below redraw the list: the click is stopped here, or the menu (menu_controller.js, a click outside it closes it) would see a button that is no longer in the page.
    save(event) {
        event.preventDefault();
        event.stopPropagation();
        const input = this.element.querySelector('[data-views-field=name]');
        const name = (input?.value ?? '').trim().slice(0, 60) || document.title.replace(/ · Fuzzphony$/, '').trim() || t('view_untitled');
        const url = location.pathname + location.search;
        const list = read().filter((v) => v.url !== url);
        list.unshift({ id: Date.now().toString(36) + Math.random().toString(36).slice(2, 6), name, url });
        write(list);
        toast(t('view_saved'));
        this.render();
    }

    rename(event) {
        event.stopPropagation();
        this.renaming = event.params.id;
        this.render();
        this.element.querySelector('[data-views-field=rename]')?.focus();
    }

    commit(event) {
        event.preventDefault();
        event.stopPropagation();
        const input = this.element.querySelector('[data-views-field=rename]');
        const name = (input?.value ?? '').trim().slice(0, 60);
        const list = read();
        const view = list.find((v) => v.id === this.renaming);
        if (view && name) {
            view.name = name;
            write(list);
            toast(t('view_renamed'));
        }
        this.renaming = null;
        this.render();
    }

    remove(event) {
        event.stopPropagation();
        write(read().filter((v) => v.id !== event.params.id));
        toast(t('view_deleted'));
        this.render();
    }

    /** Enter in a name field is the same as its button. */
    key(event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            (event.target.dataset.viewsField === 'rename' ? this.commit(event) : this.save(event));
        } else if (event.key === 'Escape' && event.target.dataset.viewsField === 'rename') {
            event.stopPropagation();
            this.renaming = null;
            this.render();
        }
    }

    render() {
        if (!this.hasListTarget) {
            return;
        }
        const list = read();
        const rows = list.map((view) => {
            const li = el('li', 'view-row');
            if (view.id === this.renaming) {
                const input = el('input');
                input.type = 'text';
                input.maxLength = 60;
                input.value = view.name;
                input.setAttribute('aria-label', t('view_name'));
                input.dataset.viewsField = 'rename';
                input.dataset.action = 'keydown->views#key';
                const ok = el('button', 'small primary', t('view_rename'));
                ok.type = 'button';
                ok.dataset.action = 'views#commit';
                li.append(input, ok);

                return li;
            }
            const link = el('a', 'view-link', view.name);
            link.href = view.url;
            const rename = el('button', 'small', t('view_rename'));
            rename.type = 'button';
            rename.dataset.action = 'views#rename';
            rename.dataset.viewsIdParam = view.id;
            rename.setAttribute('aria-label', t('view_rename') + ': ' + view.name);
            const del = el('button', 'small', t('view_delete'));
            del.type = 'button';
            del.dataset.action = 'views#remove';
            del.dataset.viewsIdParam = view.id;
            del.setAttribute('aria-label', t('view_delete') + ': ' + view.name);
            li.append(link, rename, del);

            return li;
        });
        if (rows.length === 0) {
            rows.push(el('li', 'muted', t('view_none')));
        }
        this.listTarget.replaceChildren(...rows);
    }
}
