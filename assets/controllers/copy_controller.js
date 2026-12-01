import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['button'];
    static values = { text: String };

    async copy() {
        try {
            await navigator.clipboard.writeText(this.textValue);
            const btn = this.hasButtonTarget ? this.buttonTarget : this.element;
            const original = btn.textContent;
            btn.textContent = 'Copied ✓';
            btn.classList.add('hg-copied');
            setTimeout(() => {
                btn.textContent = original;
                btn.classList.remove('hg-copied');
            }, 1800);
        } catch {
            // Clipboard unavailable in non-secure context; ignore gracefully
        }
    }
}