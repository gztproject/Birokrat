import { Controller } from '@hotwired/stimulus';
import { notify, uiMessage } from '../js/common/modal-action';

export default class extends Controller {
    static targets = ['container'];
    static values = {
        minRows: { type: Number, default: 2 },
        prototypeName: { type: String, default: '__name__' },
        minRowsMessage: { type: String, default: '' },
    };

    connect() {
        const existing = this.rows().length;
        this.containerTarget.dataset.index = String(existing);
        while (this.rows().length < this.minRowsValue) {
            this.add();
        }
    }

    add() {
        const index = Number(this.containerTarget.dataset.index || 0);
        const prototype = this.containerTarget.dataset.prototype;
        const html = prototype.replace(new RegExp(this.prototypeNameValue, 'g'), String(index));
        // A <tr> prototype only parses inside table markup; anything else goes in a <div>.
        const wrapper = document.createElement(this.containerTarget.tagName === 'TBODY' ? 'tbody' : 'div');
        wrapper.innerHTML = html;
        const row = wrapper.querySelector('[data-collection-row]') || wrapper.firstElementChild;
        if (!row) {
            return;
        }
        row.setAttribute('data-collection-row', '');
        this.containerTarget.append(row);
        this.containerTarget.dataset.index = String(index + 1);
        this.renumber();
        this.dispatch('added', { detail: { index, row } });
    }

    remove(event) {
        const rows = this.rows();
        if (rows.length <= this.minRowsValue) {
            notify(this.minRowsMessageValue || uiMessage('minRowsMessage', 'This row cannot be removed.'));
            return;
        }
        event.currentTarget.closest('[data-collection-row]').remove();
        this.renumber();
        this.dispatch('removed');
    }

    rows() {
        return this.containerTarget.querySelectorAll('[data-collection-row]');
    }

    renumber() {
        this.rows().forEach((row, index) => {
            const order = row.querySelector('[id$="_stopOrder"], .StopOrder input');
            if (order) {
                order.value = index + 1;
            }
        });
    }
}
