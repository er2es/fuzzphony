import { Controller } from '@hotwired/stimulus';

/**
 * The sync demonstration's panel: after a move the worker needs a moment, so the panel (a fragment from the server) is fetched again
 * every 700 ms until it no longer says `data-syncing`, for at most 30 seconds. A slow worker is not an error: the server's fragment says
 * "still syncing" and the page stays usable; after the timeout the polling stops and the text tells the visitor to reload later.
 */
const EVERY_MS = 700;
const GIVE_UP_MS = 30000;

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['panel', 'status'];
    static values = { url: String, active: Boolean };

    connect() {
        this.stopped = false;
        this.abort = new AbortController();
        this.polling = false;
        // a Turbo morph after a change (a POST that comes back to this page) leaves the controller connected: the panel may have turned active
        this.onMorph = (e) => e.target === this.element && setTimeout(() => this.start(), 0);
        this.element.addEventListener('turbo:morph-element', this.onMorph);
        this.start();
    }

    start() {
        if (this.activeValue && !this.polling && this.stopped === false) {
            this.polling = true;
            this.poll().finally(() => {
                this.polling = false;
            });
        }
    }

    activeValueChanged() {
        this.start();
    }

    disconnect() {
        this.stopped = true;
        this.abort?.abort(); // an in-flight poll must not write into a detached panel
        this.element.removeEventListener('turbo:morph-element', this.onMorph);
    }

    async poll() {
        const deadline = Date.now() + GIVE_UP_MS;
        while (!this.stopped && Date.now() < deadline) {
            await new Promise((resolve) => setTimeout(resolve, EVERY_MS));
            if (document.hidden) {
                continue; // a background tab does not poll; the next round checks again
            }
            try {
                const response = await fetch(this.urlValue, { signal: this.abort.signal, headers: { 'X-Requested-With': 'fetch' } });
                if (!response.ok) {
                    continue;
                }
                this.panelTarget.innerHTML = await response.text();
                this.statusTarget.textContent = this.panelTarget.querySelector('[data-status]')?.textContent.trim() ?? '';
                if (this.panelTarget.querySelector('[data-syncing]') === null) {
                    return;
                }
            } catch {
                // a failed poll is tried again until the deadline
            }
        }
    }
}
