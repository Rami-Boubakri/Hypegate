import { Controller } from '@hotwired/stimulus';

// Hides a broken <img> so the styled fallback behind it shows instead.
export default class extends Controller {
    connect() {
        // The image may have failed before Stimulus connected.
        if (this.element.complete && this.element.naturalWidth === 0) {
            this.hide();
        }
    }

    hide() {
        this.element.hidden = true;
    }
}