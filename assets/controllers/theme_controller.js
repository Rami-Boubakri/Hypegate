import { Controller } from '@hotwired/stimulus';

const STORAGE_KEY = 'hypegate-theme';

export default class extends Controller {
    static targets = ['button'];

    connect() {
        const saved = localStorage.getItem(STORAGE_KEY);
        const preferred = window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
        this.apply(saved === 'light' || saved === 'dark' ? saved : preferred);
    }

    toggle() {
        const next = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
        localStorage.setItem(STORAGE_KEY, next);
        this.apply(next);
    }

    apply(theme) {
        document.documentElement.setAttribute('data-bs-theme', theme);
        if (this.hasButtonTarget) {
            const isLight = theme === 'light';
            this.buttonTarget.setAttribute('aria-pressed', String(isLight));
            this.buttonTarget.setAttribute('aria-label', isLight ? 'Switch to dark mode' : 'Switch to light mode');
        }
    }
}