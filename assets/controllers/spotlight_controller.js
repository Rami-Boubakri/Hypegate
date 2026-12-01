import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    move(event) {
        const rect = this.element.getBoundingClientRect();
        const x = ((event.clientX - rect.left) / rect.width) * 100;
        const y = ((event.clientY - rect.top) / rect.height) * 100;
        this.element.style.setProperty('--mx', `${x.toFixed(1)}%`);
        this.element.style.setProperty('--my', `${y.toFixed(1)}%`);
    }
}