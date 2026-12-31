import { Controller } from '@hotwired/stimulus';
import { nextCollectionIndex } from '../js/common/collection-index';
import { formatDecimal, formatPrice, parseAmount } from '../js/common/format';
import { notify, uiMessage } from '../js/common/modal-action';
import { lineTotal, rentalDays, unitPrice } from '../js/common/rental-pricing';

/**
 * The rental form: copies a picked price-list item into its line, keeps the
 * totals up to date and shows how many units are free on the chosen days.
 */
export default class extends Controller {
    static targets = ['organization', 'from', 'to', 'lines', 'discount', 'days', 'subtotal', 'total'];

    static values = {
        availabilityUrl: String,
        // The rental being edited does not compete with itself for equipment.
        except: { type: String, default: '' },
        freeLabel: { type: String, default: 'free' },
    };

    /** Free units by price-list item id, for the chosen days; empty until the server answers. */
    free = {};

    connect() {
        this.syncDates();
        this.filterProducts();
        if (this.rows().length === 0) {
            this.add();
        }
        this.recalculate();
        this.refreshAvailability();
    }

    rows() {
        return [...this.linesTarget.querySelectorAll('tr.rental-line')];
    }

    field(row, suffix) {
        return row.querySelector(`[id$="_${suffix}"]`);
    }

    syncDates() {
        if (this.hasFromTarget && this.hasToTarget && this.fromTarget.value) {
            this.toTarget.min = this.fromTarget.value;
        }
    }

    onDatesChange() {
        // A rental that starts later than it ended is moved, not turned around.
        if (this.fromTarget.value && this.toTarget.value && this.toTarget.value < this.fromTarget.value) {
            this.toTarget.value = this.fromTarget.value;
            this.toTarget.dispatchEvent(new Event('change', { bubbles: true }));
            return;
        }
        this.syncDates();
        this.recalculate();
        this.refreshAvailability();
    }

    onOrganizationChange() {
        this.filterProducts();
        this.refreshAvailability();
    }

    /** Only the price list of the chosen organization can be picked from. */
    filterProducts() {
        const organization = this.hasOrganizationTarget ? this.organizationTarget.value : '';
        this.linesTarget.querySelectorAll('select[id$="_product"] option').forEach((option) => {
            const other = Boolean(option.value) && Boolean(organization) && option.dataset.organization !== organization;
            option.hidden = other;
            option.disabled = other && !option.selected;
        });
    }

    add() {
        const prototype = this.linesTarget.dataset.prototype;
        if (!prototype) {
            return;
        }
        // Not the row count: a form shown again after a line was removed has gaps in its keys.
        const names = [...this.linesTarget.querySelectorAll('[name]')].map((input) => input.name);
        const index = nextCollectionIndex(names, prototype, '__name__', this.rows().length);
        const wrapper = document.createElement('tbody');
        wrapper.innerHTML = prototype.replaceAll('__name__', String(index));
        const row = wrapper.querySelector('tr');
        if (!row) {
            return;
        }
        this.linesTarget.append(row);
        const quantity = this.field(row, 'quantity');
        if (quantity && !quantity.value) {
            quantity.value = '1';
        }
        this.filterProducts();
        this.recalculate();
        this.field(row, 'product')?.focus();
    }

    remove(event) {
        if (this.rows().length <= 1) {
            notify(uiMessage('minRowsMessage', 'This row cannot be removed.'));
            return;
        }
        event.currentTarget.closest('tr').remove();
        this.recalculate();
    }

    /** Copies the name, unit and prices of the picked item into its line. */
    onProductChange(event) {
        const row = event.currentTarget.closest('tr');
        const option = event.currentTarget.selectedOptions[0];
        if (!option || !option.value) {
            this.recalculate();
            return;
        }
        this.field(row, 'name').value = option.dataset.name || '';
        this.field(row, 'unit').value = option.dataset.unit || '';
        this.field(row, 'priceFirstDay').value = formatDecimal(option.dataset.first || '');
        this.field(row, 'priceExtraDay').value = formatDecimal(option.dataset.extra || '');
        const quantity = this.field(row, 'quantity');
        if (!quantity.value) {
            quantity.value = '1';
        }
        this.recalculate();
    }

    recalculate() {
        const days = rentalDays(this.fromTarget.value, this.toTarget.value) ?? 1;
        if (this.hasDaysTarget) {
            this.daysTarget.value = String(days);
        }

        // What all the lines of one item ask for together is what has to be free.
        const asked = {};
        const rows = this.rows();
        rows.forEach((row) => {
            const product = this.field(row, 'product')?.value;
            if (product) {
                asked[product] = (asked[product] || 0) + parseAmount(this.field(row, 'quantity')?.value);
            }
        });

        let subtotal = 0;
        rows.forEach((row) => {
            const option = this.field(row, 'product')?.selectedOptions[0];
            const extraInput = this.field(row, 'priceExtraDay');
            // A line written by hand is charged per day only when it names a price for further days.
            const perDay = option && option.value ? option.dataset.perDay === '1' : extraInput.value.trim() !== '';
            extraInput.disabled = Boolean(option && option.value) && !perDay;
            if (extraInput.disabled) {
                extraInput.value = '';
            }

            const price = unitPrice(perDay, parseAmount(this.field(row, 'priceFirstDay')?.value), parseAmount(extraInput.value), days);
            const total = lineTotal(parseAmount(this.field(row, 'quantity')?.value), price, parseAmount(this.field(row, 'discount')?.value));
            const totalInput = row.querySelector('input.lineTotal');
            if (totalInput) {
                totalInput.value = `${formatPrice(total)} €`;
            }
            subtotal += total;

            const hint = row.querySelector('.rental-line-free');
            if (hint) {
                const free = option && option.value ? this.free[option.value] : undefined;
                hint.hidden = free === undefined;
                if (free !== undefined) {
                    hint.textContent = `${this.freeLabelValue}: ${formatDecimal(free)}`;
                    hint.classList.toggle('text-danger', asked[option.value] > free);
                }
            }
        });

        const discount = parseAmount(this.hasDiscountTarget ? this.discountTarget.value : 0);
        if (this.hasSubtotalTarget) {
            this.subtotalTarget.value = formatPrice(subtotal);
        }
        if (this.hasTotalTarget) {
            this.totalTarget.value = formatPrice(Math.round(subtotal * (1 - discount / 100) * 100) / 100);
        }
    }

    async refreshAvailability() {
        const organization = this.hasOrganizationTarget ? this.organizationTarget.value : '';
        if (!this.availabilityUrlValue || !organization || !this.fromTarget.value || !this.toTarget.value) {
            return;
        }
        const url = new URL(this.availabilityUrlValue, window.location.origin);
        url.searchParams.set('organization', organization);
        url.searchParams.set('from', this.fromTarget.value);
        url.searchParams.set('to', this.toTarget.value);
        if (this.exceptValue) {
            url.searchParams.set('except', this.exceptValue);
        }
        // Only the answer to the latest question counts: the days may have changed while it was on its way.
        const asked = url.toString();
        this.lastAvailabilityRequest = asked;
        try {
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } });
            if (!response.ok || this.lastAvailabilityRequest !== asked) {
                return;
            }
            const data = await response.json();
            this.free = data.free || {};
        } catch (error) {
            // The hints are a help, not a condition: the form works without them.
            this.free = {};
        }
        this.recalculate();
    }
}
