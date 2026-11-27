import { Controller } from '@hotwired/stimulus';

// Shows or hides every password field inside the element.
// The button says what it does and exposes its state with aria-pressed.
export default class extends Controller {
    static targets = ['button'];

    toggle() {
        const inputs = this.element.querySelectorAll('input[type="password"], input[data-password-visible]');
        const show = this.buttonTarget.getAttribute('aria-pressed') !== 'true';

        inputs.forEach((input) => {
            input.type = show ? 'text' : 'password';
            input.toggleAttribute('data-password-visible', show);
        });

        this.buttonTarget.setAttribute('aria-pressed', String(show));
        this.buttonTarget.textContent = show ? 'Hide password' : 'Show password';
    }
}