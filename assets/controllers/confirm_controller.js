import { Controller } from '@hotwired/stimulus';

// Asks the user to confirm before a destructive form is submitted.
// Only a UX safeguard: the server still checks CSRF and permissions.
export default class extends Controller {
    static values = { message: { type: String, default: 'Are you sure?' } };

    ask(event) {
        if (!window.confirm(this.messageValue)) {
            event.preventDefault();
        }
    }
}