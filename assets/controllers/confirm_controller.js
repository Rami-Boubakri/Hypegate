import { Controller } from '@hotwired/stimulus';

// Opens a themed, accessible confirmation modal before submitting a destructive form.
// Only a UX safeguard: the server still checks CSRF and permissions.
export default class extends Controller {
    static values = {
        message: { type: String, default: 'Are you sure?' },
        title: { type: String, default: 'Confirm action' },
        confirmLabel: { type: String, default: 'Yes, confirm' },
        cancelLabel: { type: String, default: 'Keep it' },
    };

    connect() {
        this.confirmed = false;
        this.modalEl = null;
        this.handleKeydown = (e) => {
            if (e.key === 'Escape') {
                this.close();
            }
        };
    }

    disconnect() {
        this.close();
    }

    ask(event) {
        if (this.confirmed) {
            this.confirmed = false;
            return;
        }

        event.preventDefault();
        this.open(event.currentTarget);
    }

    open(form) {
        this.close();

        const backdrop = document.createElement('div');
        backdrop.className = 'hg-confirm-backdrop';
        backdrop.setAttribute('role', 'dialog');
        backdrop.setAttribute('aria-modal', 'true');
        backdrop.setAttribute('aria-labelledby', 'hg-confirm-title');

        const dialog = document.createElement('div');
        dialog.className = 'hg-confirm-dialog';

        const icon = document.createElement('div');
        icon.className = 'hg-confirm-icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = '⚠';

        const title = document.createElement('h2');
        title.id = 'hg-confirm-title';
        title.className = 'hg-confirm-title';
        title.textContent = this.titleValue;

        const body = document.createElement('p');
        body.className = 'hg-confirm-message';
        body.textContent = this.messageValue;

        const actions = document.createElement('div');
        actions.className = 'hg-confirm-actions';

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'btn btn-outline-secondary';
        cancelBtn.textContent = this.cancelLabelValue;
        cancelBtn.addEventListener('click', () => this.close());

        const confirmBtn = document.createElement('button');
        confirmBtn.type = 'button';
        confirmBtn.className = 'btn btn-danger';
        confirmBtn.textContent = this.confirmLabelValue;
        confirmBtn.addEventListener('click', () => {
            this.close();
            this.confirmed = true;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        });

        actions.append(cancelBtn, confirmBtn);
        dialog.append(icon, title, body, actions);
        backdrop.append(dialog);

        backdrop.addEventListener('click', (e) => {
            if (e.target === backdrop) {
                this.close();
            }
        });

        document.body.append(backdrop);
        document.addEventListener('keydown', this.handleKeydown);
        this.modalEl = backdrop;

        cancelBtn.focus();
    }

    close() {
        document.removeEventListener('keydown', this.handleKeydown);
        if (this.modalEl) {
            this.modalEl.remove();
            this.modalEl = null;
        }
    }
}