import { Controller } from '@hotwired/stimulus';

// A form that never submits by itself (its fields act through Live Components or data-action): the CSP has no 'unsafe-inline', so no onsubmit="return false".
export default class extends Controller {
    submit(event) {
        event.preventDefault();
    }
}
