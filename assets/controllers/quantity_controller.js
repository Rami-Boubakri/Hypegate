import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'subtotal'];
    static values = {
        price: Number,
        min: { type: Number, default: 1 },
        max: { type: Number, default: 10 },
    };

    connect() {
        this.updateSubtotal();
    }

    decrement() {
        const current = parseInt(this.inputTarget.value, 10) || this.minValue;
        this.inputTarget.value = Math.max(this.minValue, current - 1);
        this.updateSubtotal();
    }

    increment() {
        const current = parseInt(this.inputTarget.value, 10) || this.minValue;
        this.inputTarget.value = Math.min(this.maxValue, current + 1);
        this.updateSubtotal();
    }

    updateSubtotal() {
        if (!this.hasSubtotalTarget) return;
        const qty = Math.max(this.minValue, Math.min(this.maxValue, parseInt(this.inputTarget.value, 10) || this.minValue));
        if (!this.priceValue || this.priceValue <= 0) {
            this.subtotalTarget.textContent = 'Free';
        } else {
            const total = ((this.priceValue * qty) / 1000).toFixed(3);
            this.subtotalTarget.textContent = `${total} TND`;
        }
    }
}