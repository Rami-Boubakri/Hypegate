import { Controller } from '@hotwired/stimulus';

const STEPS = [
    {
        selector: '.hg-hero-search',
        title: 'Search any event instantly',
        body: 'Type an artist, tech meetup, match or city here to jump straight to matching events.',
    },
    {
        selector: '[data-tour="events"]',
        title: 'Browse & filter the full catalogue',
        body: 'Open Events to filter by category, city, date range, max price in TND and available seats.',
    },
    {
        selector: '[data-tour="cart"]',
        title: 'Your cart & instant checkout',
        body: 'Add tickets from any event page — your cart badge updates live and confirms reservations in one click.',
    },
    {
        selector: '[data-tour="tickets"]',
        title: 'Your QR code tickets',
        body: 'Every confirmed reservation lives here with its scannable QR code and one-click ticket code copy.',
    },
    {
        selector: '[data-tour="account"]',
        title: 'Profile & account security',
        body: 'Manage your contact details, change your password, switch dark/light mode, or sign out safely.',
    },
];

export default class extends Controller {
    start() {
        this.steps = STEPS.filter((s) => document.querySelector(s.selector));
        if (!this.steps.length) return;
        this.index = 0;
        this.buildOverlay();
        this.renderStep();
    }

    buildOverlay() {
        this.cleanup();

        this.clickCatcher = document.createElement('div');
        this.clickCatcher.className = 'hg-tour-catcher';
        this.clickCatcher.addEventListener('click', () => this.cleanup());

        this.spotlight = document.createElement('div');
        this.spotlight.className = 'hg-tour-spotlight';

        this.popover = document.createElement('div');
        this.popover.className = 'hg-tour-popover';
        this.popover.setAttribute('role', 'dialog');
        this.popover.setAttribute('aria-modal', 'true');

        document.body.append(this.clickCatcher, this.spotlight, this.popover);

        this.onKeyDown = (e) => {
            if (e.key === 'Escape') this.cleanup();
            if (e.key === 'ArrowRight') this.next();
            if (e.key === 'ArrowLeft') this.prev();
        };
        this.onResize = () => this.positionCurrent();
        window.addEventListener('keydown', this.onKeyDown);
        window.addEventListener('resize', this.onResize);
        window.addEventListener('scroll', this.onResize, true);
    }

    renderStep() {
        const step = this.steps[this.index];
        const target = document.querySelector(step.selector);
        if (!target) return;

        target.scrollIntoView({ behavior: 'smooth', block: 'center' });

        const dots = this.steps
            .map((_, i) => `<span class="hg-tour-dot ${i === this.index ? 'active' : ''}"></span>`)
            .join('');

        this.popover.innerHTML = `
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="hg-tour-step-label">Step ${this.index + 1} of ${this.steps.length}</span>
                <button type="button" class="btn-close btn-close-white" data-tour-close aria-label="Close tour"></button>
            </div>
            <h3 class="h6 fw-bold mb-1 text-white">${step.title}</h3>
            <p class="small hg-tour-body mb-3">${step.body}</p>
            <div class="d-flex justify-content-between align-items-center">
                <div class="d-flex gap-1">${dots}</div>
                <div class="d-flex gap-2">
                    ${this.index > 0 ? '<button type="button" class="btn btn-sm btn-outline-light" data-tour-prev>Back</button>' : ''}
                    <button type="button" class="btn btn-sm btn-primary" data-tour-next>${this.index === this.steps.length - 1 ? 'Done' : 'Next →'}</button>
                </div>
            </div>
        `;

        this.popover.querySelector('[data-tour-close]').addEventListener('click', () => this.cleanup());
        const prevBtn = this.popover.querySelector('[data-tour-prev]');
        if (prevBtn) prevBtn.addEventListener('click', () => this.prev());
        this.popover.querySelector('[data-tour-next]').addEventListener('click', () => this.next());

        this.positionCurrent();
        setTimeout(() => this.positionCurrent(), 260);
    }

    positionCurrent() {
        const step = this.steps?.[this.index];
        const target = step && document.querySelector(step.selector);
        if (!target || !this.spotlight || !this.popover) return;

        const rect = target.getBoundingClientRect();
        const pad = 6;
        this.spotlight.style.top = `${rect.top - pad}px`;
        this.spotlight.style.left = `${rect.left - pad}px`;
        this.spotlight.style.width = `${rect.width + pad * 2}px`;
        this.spotlight.style.height = `${rect.height + pad * 2}px`;

        const popH = this.popover.offsetHeight || 180;
        const spaceBelow = window.innerHeight - rect.bottom;
        const top = spaceBelow > popH + 24
            ? rect.bottom + 16
            : Math.max(16, rect.top - popH - 16);
        const left = Math.min(window.innerWidth - 356, Math.max(16, rect.left + rect.width / 2 - 170));

        this.popover.style.top = `${top}px`;
        this.popover.style.left = `${left}px`;
    }

    next() {
        if (this.index < this.steps.length - 1) {
            this.index++;
            this.renderStep();
        } else {
            this.cleanup();
        }
    }

    prev() {
        if (this.index > 0) {
            this.index--;
            this.renderStep();
        }
    }

    cleanup() {
        if (this.clickCatcher) this.clickCatcher.remove();
        if (this.spotlight) this.spotlight.remove();
        if (this.popover) this.popover.remove();
        if (this.onKeyDown) window.removeEventListener('keydown', this.onKeyDown);
        if (this.onResize) {
            window.removeEventListener('resize', this.onResize);
            window.removeEventListener('scroll', this.onResize, true);
        }
    }

    disconnect() {
        this.cleanup();
    }
}