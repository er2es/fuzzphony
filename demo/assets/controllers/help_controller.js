import { Controller } from '@hotwired/stimulus';

/**
 * The keyboard help: a native modal <dialog> (the browser traps the focus inside it, closes it on Escape and gives the focus back to what opened it).
 * "?" (shortcut_controller.js) and the footer button open it. The list of keys is in templates/_shortcuts.html.twig: keep it in step with the scripts.
 */
export default class extends Controller {
    static targets = ['dialog'];

    connect() {
        this.onOpen = () => this.open();
        document.addEventListener('help:open', this.onOpen);
    }

    disconnect() {
        document.removeEventListener('help:open', this.onOpen);
    }

    open() {
        if (!this.dialogTarget.open) {
            this.dialogTarget.showModal();
        }
    }

    close() {
        this.dialogTarget.close();
    }

    /** A click on the backdrop (the dialog element itself, outside its content) closes it. */
    backdrop(event) {
        if (event.target === this.dialogTarget) {
            this.close();
        }
    }
}
