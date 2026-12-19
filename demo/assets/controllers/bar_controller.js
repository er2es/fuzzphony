import { Controller } from '@hotwired/stimulus';

/*
 * A bar's width (and a tile's hue) are data, not markup: the page's Content-Security-Policy has no 'unsafe-inline' for styles, so a
 * style="" attribute would be refused. The template writes data-bar-w-value / data-bar-hue-value; this sets the value through the CSSOM,
 * which the policy allows. The *Changed callbacks run on connect and again when Turbo or a Live Component morphs a new value into the element.
 */
export default class extends Controller {
    static values = { w: Number, hue: Number };

    wValueChanged() {
        if (this.hasWValue) {
            this.element.style.width = `${this.wValue}%`;
        }
    }

    hueValueChanged() {
        if (this.hasHueValue) {
            this.element.style.setProperty('--h', String(this.hueValue));
        }
    }
}
