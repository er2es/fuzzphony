import { Controller } from '@hotwired/stimulus';
import { t, toast } from '../ui.js';

/**
 * Optimistic edits with undo, for the Places rows and the Synonyms list (data-controller="optimistic", data-optimistic-kind-value="place-delete | place-save | synonyms").
 *
 * The page changes at once (the row disappears, the row's cells show the new values, a new row appears, the Save button says "Saving…"); the same POST the plain form would
 * make goes to the same endpoint with `Accept: application/json` (the CSRF token and the stale-form `expect` of the form travel as they always did). The server answers
 * {ok, message, line, error}. On success a toast says "Saved" with an Undo for 8 seconds, and the page is fetched again so it shows what the server has. On a failure the
 * change is taken back and the reason is shown. Undo is one more POST to the same endpoint that puts the old values back, with the `expect` of what it replaces.
 * "Put the shipped sample back" (reset) is not optimistic: it stays a plain form.
 */
export default class extends Controller {
    static values = { kind: String };

    async submit(event) {
        if (event.submitter?.value === 'reset') {
            return;
        }
        event.preventDefault();
        const form = this.element;
        const data = new FormData(form);
        if (event.submitter?.name) {
            data.set(event.submitter.name, event.submitter.value);
        }
        const undoFields = this.undoFor(form, data);
        const rollback = this.apply(form, data);
        const answer = await this.send(form.getAttribute('action'), data);
        if (!answer.ok) {
            rollback();
            toast(t('rolled_back', { reason: answer.error }), { kind: 'bad' });

            return;
        }
        const undo = undoFields(answer.json); // before `committed`: the undo of a synonyms save is the text the page had until now
        this.committed(form, data);
        toast(this.message(data), { action: { label: t('undo'), run: () => this.undo(form.getAttribute('action'), undo) } });
        this.refresh(form, data);
    }

    /** The toast's text, in the visitor's language (the server's own sentence is English). */
    message(data) {
        if (this.kindValue === 'synonyms') {
            return t('synonyms_saved');
        }

        return t(this.kindValue === 'place-delete' ? 'row_deleted' : String(data.get('line') || '') === '' ? 'row_added' : 'row_saved');
    }

    /** The POST, as the plain form would make it, but asking for JSON. */
    async send(url, data) {
        try {
            const response = await fetch(url, { method: 'POST', body: data, headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' } });
            let json = {};
            try {
                json = await response.json();
            } catch {
                json = {};
            }
            if (response.ok && json.ok !== false) {
                return { ok: true, json };
            }
            const fallback = response.status === 429 ? t('rate_limited') : response.status >= 500 ? t('server_error') : t('rolled_back', { reason: '' }).replace(/:\s*$/, '');

            return { ok: false, error: json.error || fallback };
        } catch {
            return { ok: false, error: t('offline') };
        }
    }

    async undo(url, fields) {
        const data = new FormData();
        for (const [name, value] of Object.entries(fields)) {
            data.set(name, value);
        }
        const answer = await this.send(url, data);
        if (!answer.ok) {
            toast(t('undo_failed', { reason: answer.error }), { kind: 'bad' });

            return;
        }
        toast(t('undone'));
        if (this.kindValue === 'synonyms') {
            const field = this.element.querySelector('textarea');
            if (field) {
                field.value = fields.body;
                field.defaultValue = fields.body;
            }

            return;
        }
        window.Turbo ? window.Turbo.visit(this.pageUrl(), { action: 'replace' }) : location.reload();
    }

    /** The page without `edit` (an edit that is saved or undone leaves the edit form). */
    pageUrl() {
        const url = new URL(location.href);
        url.searchParams.delete('edit');
        url.hash = '';

        return url.href;
    }

    /** What the undo POST carries, as a function of the server's answer (the new row's line is only known after an add). */
    undoFor(form, data) {
        const base = { _token: data.get('_token') };
        if (this.kindValue === 'synonyms') {
            const field = form.querySelector('textarea');

            return () => ({ ...base, body: field.defaultValue });
        }
        const locale = data.get('locale');
        const row = (source) => ({ id: source.id, name: source.name, kind: source.kind, parent: source.parent, valid_to: source.valid_to });
        if (this.kindValue === 'place-delete') {
            const old = JSON.parse(form.dataset.optimisticRow || '{}');

            return () => ({ ...base, locale, action: 'save', line: '', ...row(old) });
        }
        const line = String(data.get('line') || '');
        const fresh = { id: data.get('id'), name: data.get('name') };
        if (line === '') {
            return (json) => ({ ...base, locale, action: 'delete', line: String(json.line || ''), expect: fresh.id + '|' + fresh.name });
        }
        const old = Object.fromEntries([...form.querySelectorAll('input[name], select[name]')].map((f) => [f.name, f.tagName === 'SELECT' ? ([...f.options].find((o) => o.defaultSelected)?.value ?? f.options[0]?.value ?? '') : f.defaultValue]));

        return () => ({ ...base, locale, action: 'save', line, expect: fresh.id + '|' + fresh.name, ...row(old) });
    }

    /** Changes the page at once; returns the function that takes the change back. */
    apply(form, data) {
        if (this.kindValue === 'synonyms') {
            const button = form.querySelector('button[type=submit]');
            const label = button?.textContent;
            this.label = label;
            form.setAttribute('aria-busy', 'true');
            if (button) {
                button.disabled = true;
                button.textContent = t('saving');
            }

            return () => this.settle(form, button, label);
        }
        if (this.kindValue === 'place-delete') {
            const tr = form.closest('tr');
            tr.hidden = true;

            return () => {
                tr.hidden = false;
            };
        }
        const line = String(data.get('line') || '');
        const body = document.querySelector('section[aria-labelledby=pl-rows] tbody');
        if (line === '') {
            const tr = document.createElement('tr');
            tr.className = 'is-pending';
            for (const value of ['', data.get('name'), data.get('kind'), '', data.get('parent'), data.get('id'), data.get('valid_to')]) {
                tr.append(Object.assign(document.createElement('td'), { textContent: value }));
            }
            body?.append(tr);

            return () => tr.remove();
        }
        const tr = document.querySelector(`tr[data-line="${CSS.escape(line)}"]`);
        const cells = tr ? ['name', 'kind', 'parent', 'id', 'valid_to'].map((column) => [tr.querySelector(`[data-col="${column}"]`), column]).filter(([cell]) => cell) : [];
        const before = cells.map(([cell]) => cell.innerHTML);
        for (const [cell, column] of cells) {
            cell.textContent = String(data.get(column) ?? '');
        }

        return () => cells.forEach(([cell], i) => {
            cell.innerHTML = before[i];
        });
    }

    settle(form, button, label) {
        form.removeAttribute('aria-busy');
        if (button) {
            button.disabled = false;
            button.textContent = label;
        }
    }

    committed(form, data) {
        if (this.kindValue === 'synonyms') {
            const field = form.querySelector('textarea');
            field.defaultValue = field.value;
            const button = form.querySelector('button[type=submit]');
            this.settle(form, button, this.label);
        }
    }

    /** The page is fetched again so it shows the server's rows (and the fingerprint the edit may have changed). */
    refresh(form, data) {
        if (this.kindValue === 'synonyms') {
            return;
        }
        if (this.kindValue === 'place-save' && String(data.get('line') || '') === '') {
            form.reset();
        }
        const url = this.kindValue === 'place-save' ? this.pageUrl() : location.href;
        window.Turbo ? window.Turbo.visit(url, { action: 'replace' }) : location.reload();
    }
}
