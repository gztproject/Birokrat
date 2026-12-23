import { Controller } from '@hotwired/stimulus';
import { nextCollectionIndex } from '../js/common/collection-index';
import { formatPrice, parseAmount } from '../js/common/format';
import { notify, uiMessage } from '../js/common/modal-action';
import { moveRow, startRowDrag } from '../js/common/row-drag';

function daysBetween(fromValue, toValue) {
    if (!fromValue || !toValue) {
        return null;
    }
    const from = new Date(`${fromValue}T00:00:00`);
    const to = new Date(`${toValue}T00:00:00`);
    return Math.round((to - from) / 86400000);
}

function toIsoDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function addDays(dateValue, days) {
    const date = new Date(`${dateValue}T00:00:00`);
    date.setDate(date.getDate() + Number(days || 0));
    return toIsoDate(date);
}

export default class extends Controller {
    static targets = [
        'issuer',
        'number',
        'dateOfIssue',
        'dueDate',
        'dueInDays',
        'from',
        'to',
        'items',
        'discount',
        'total',
        'addButton',
        'handleTemplate',
        'suggestions',
    ];

    /** Lines the issuer invoiced before, by lower-case name. */
    suggestions = new Map();

    connect() {
        this.syncLinkedDates();
        this.recalculate();
        this.refreshNumber();
        this.refreshSuggestions();
        if (this.hasDueDateTarget && this.dueDateTarget.value) {
            // A draft opened for editing, or a form shown again, already has its due date.
            // Show its term; fetching the issuer's default here would overwrite the date.
            this.onDueDateChange();
        } else {
            this.refreshDueInDays();
        }
        if (this.hasItemsTarget && this.itemsTarget.querySelectorAll('tr.invoice-item').length === 0) {
            this.addItem();
        }
    }

    syncLinkedDates() {
        if (this.hasFromTarget && this.hasToTarget && this.fromTarget.value) {
            this.toTarget.min = this.fromTarget.value;
        }
    }

    onFromChange() {
        if (this.hasToTarget) {
            this.toTarget.min = this.fromTarget.value;
        }
        this.onIssueDateChange();
    }

    onIssueDateChange() {
        if (!this.hasDateOfIssueTarget || !this.dateOfIssueTarget.value) {
            return;
        }
        if (this.hasToTarget) {
            this.toTarget.value = this.dateOfIssueTarget.value;
        }
        if (this.hasDueInDaysTarget && this.hasDueDateTarget) {
            this.dueDateTarget.value = addDays(this.dateOfIssueTarget.value, this.dueInDaysTarget.value);
        }
        this.refreshNumber();
    }

    onDueDateChange() {
        if (!this.hasDueDateTarget || !this.hasDateOfIssueTarget || !this.hasDueInDaysTarget) {
            return;
        }
        const days = daysBetween(this.dateOfIssueTarget.value, this.dueDateTarget.value);
        if (days !== null) {
            this.dueInDaysTarget.value = days;
        }
    }

    onDueInDaysChange() {
        if (!this.hasDateOfIssueTarget || !this.hasDueDateTarget || !this.hasDueInDaysTarget) {
            return;
        }
        if (this.dateOfIssueTarget.value) {
            this.dueDateTarget.value = addDays(this.dateOfIssueTarget.value, this.dueInDaysTarget.value);
        }
    }

    async refreshNumber() {
        if (!this.hasIssuerTarget || !this.hasNumberTarget || !this.hasDateOfIssueTarget) {
            return;
        }
        const body = new URLSearchParams({
            issuerId: this.issuerTarget.value,
            dateOfIssue: this.dateOfIssueTarget.value,
        });
        const response = await fetch('/dashboard/invoice/getNewNumber', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });
        const data = await response.json();
        if (data?.[0]?.status === 'ok') {
            this.numberTarget.value = data[0].data[0];
        }
    }

    async refreshDueInDays() {
        if (!this.hasIssuerTarget || !this.hasDueInDaysTarget) {
            return;
        }
        const body = new URLSearchParams({ issuerId: this.issuerTarget.value });
        const response = await fetch('/dashboard/invoice/getDefaultDueInDays', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });
        const data = await response.json();
        if (data?.[0]?.status === 'ok') {
            this.dueInDaysTarget.value = data[0].data[0];
            this.onDueInDaysChange();
        }
    }

    /** Fills the list the name fields offer with the lines the issuer has invoiced before. */
    async refreshSuggestions() {
        if (!this.hasIssuerTarget || !this.hasSuggestionsTarget) {
            return;
        }
        const body = new URLSearchParams({ issuerId: this.issuerTarget.value });
        const response = await fetch('/dashboard/invoice/getItemSuggestions', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });
        const data = await response.json();
        const lines = data?.[0]?.status === 'ok' ? data[0].data : [];
        this.suggestions = new Map(lines.map((line) => [line.name.toLowerCase(), line]));
        this.suggestionsTarget.replaceChildren(...lines.map((line) => {
            const option = document.createElement('option');
            option.value = line.name;
            return option;
        }));
    }

    /** A name picked from the list brings the unit and price it was last invoiced with. */
    onItemInput(event) {
        // Typing reports insertText, deleteContentBackward and so on; a pick replaces the whole text.
        if (event.inputType && event.inputType !== 'insertReplacementText') {
            return;
        }
        this.fillFromSuggestion(event.target, true);
    }

    /** A name typed out in full does the same, but only on a line that has no price yet. */
    onItemChange(event) {
        this.fillFromSuggestion(event.target, false);
    }

    fillFromSuggestion(field, replacePrice) {
        if (!field.matches('[id$="_name"]')) {
            return;
        }
        const line = this.suggestions.get(field.value.trim().toLowerCase());
        const row = field.closest('tr');
        const price = row.querySelector('[id$="_price"]');
        const unit = row.querySelector('[id$="_unit"]');
        if (!line || !price || !unit || (!replacePrice && parseAmount(price.value) !== 0)) {
            return;
        }
        // The spelling it was invoiced with, whatever the letter case typed.
        field.value = line.name;
        unit.value = line.unit;
        price.value = line.price;
        this.recalculate();
    }

    addItem() {
        const prototype = this.itemsTarget.dataset.prototype;
        if (!prototype) {
            return;
        }
        // Not the row count: a form shown again after a line was removed has gaps in its keys.
        const names = [...this.itemsTarget.querySelectorAll('[name]')].map((field) => field.name);
        const index = nextCollectionIndex(names, prototype, '__name__', this.itemsTarget.querySelectorAll('tr.invoice-item').length);
        const html = prototype.replaceAll('__name__', String(index));
        const fields = this.extractItemFields(html, index);
        const wrapper = document.createElement('tbody');
        wrapper.innerHTML = `<tr class="invoice-item invoice-item-tr-${index}">
            ${this.hasHandleTemplateTarget ? this.handleTemplateTarget.innerHTML : ''}
            <td class="codeInput">${fields.code}</td>
            <td class="nameInput">${fields.name}</td>
            <td class="quantityInput">${fields.quantity}</td>
            <td class="unitInput">${fields.unit}</td>
            <td class="priceInput">${fields.price}</td>
            <td class="discountInput">${fields.discount}</td>
            <td class="valueInput"><input id="iiValue_${index}" class="form-control valueInput" type="text" placeholder="0,00" readonly></td>
            <td class="removeBtn"><button type="button" class="btn btn-sm btn-danger" data-action="invoice-form#removeItem"><i class="fa fa-minus" aria-hidden="true"></i></button></td>
        </tr>`;
        const row = wrapper.firstElementChild;
        this.itemsTarget.append(row);
        const code = row.querySelector('[id$="_code"]');
        const quantity = row.querySelector('[id$="_quantity"]');
        const unit = row.querySelector('[id$="_unit"]');
        const discount = row.querySelector('[id$="_discount"]');
        if (code) {
            code.value = String(index + 1);
        }
        if (quantity && !quantity.value) {
            quantity.value = '1';
        }
        if (unit && !unit.value) {
            unit.value = 'x';
        }
        if (discount && !discount.value) {
            discount.value = '0';
        }
        this.recalculate();
    }

    extractItemFields(html, index) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const pick = (suffix) => {
            const field = doc.getElementById(`invoice_invoiceItemCommands_${index}_${suffix}`)
                || doc.querySelector(`[name$="[${index}][${suffix}]"]`);
            if (!field) {
                return '';
            }
            field.classList.add('form-control');
            return field.outerHTML;
        };
        return {
            code: pick('code'),
            name: pick('name'),
            quantity: pick('quantity'),
            unit: pick('unit'),
            price: pick('price'),
            discount: pick('discount'),
        };
    }

    removeItem(event) {
        const rows = this.itemsTarget.querySelectorAll('tr.invoice-item');
        if (rows.length <= 1) {
            notify(uiMessage('lastItemMessage', 'An invoice needs at least one item.'));
            return;
        }
        event.currentTarget.closest('tr').remove();
        this.recalculate();
    }

    startDrag(event) {
        startRowDrag(event, event.currentTarget.closest('tr'), () => this.recalculate());
    }

    moveItem(event) {
        const direction = { ArrowUp: -1, ArrowDown: 1 }[event.key];
        if (!direction) {
            return;
        }
        event.preventDefault();
        const row = event.currentTarget.closest('tr');
        if (moveRow(row, direction)) {
            this.recalculate();
            row.scrollIntoView({ block: 'nearest' });
        }
    }

    recalculate() {
        if (!this.hasItemsTarget) {
            return;
        }
        let subtotal = 0;
        this.itemsTarget.querySelectorAll('tr.invoice-item').forEach((row, index) => {
            const quantity = parseAmount(row.querySelector('[id$="_quantity"]')?.value);
            const price = parseAmount(row.querySelector('[id$="_price"]')?.value);
            const discount = parseAmount(row.querySelector('[id$="_discount"]')?.value);
            const value = (quantity || 1) * price * (1 - discount / 100);
            const valueInput = row.querySelector('.valueInput input, input.valueInput');
            if (valueInput) {
                valueInput.value = `${formatPrice(value)} €`;
            }
            const code = row.querySelector('[id$="_code"]');
            if (code) {
                code.value = index + 1;
            }
            subtotal += value;
        });
        const invoiceDiscount = parseAmount(this.hasDiscountTarget ? this.discountTarget.value : 0);
        if (this.hasTotalTarget) {
            this.totalTarget.value = formatPrice(subtotal * (1 - invoiceDiscount / 100));
        }
    }
}
