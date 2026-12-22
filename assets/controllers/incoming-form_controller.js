import { Controller } from '@hotwired/stimulus';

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

function daysBetween(fromValue, toValue) {
    if (!fromValue || !toValue) {
        return null;
    }
    const from = new Date(`${fromValue}T00:00:00`);
    const to = new Date(`${toValue}T00:00:00`);
    return Math.round((to - from) / 86400000);
}

export default class extends Controller {
    static targets = ['paidOnSpot', 'paymentMethod', 'dueInDaysWrap', 'dueDateWrap', 'dateOfIssue', 'dueDate', 'dueInDays'];
    static values = { preset: { type: Boolean, default: true } };

    connect() {
        if (this.hasPaidOnSpotTarget && this.presetValue) {
            this.paidOnSpotTarget.checked = true;
        }
        this.togglePaidOnSpot();
        this.onDueDateChange();
    }

    // Paid on the spot needs a payment method; otherwise it needs a due date.
    togglePaidOnSpot() {
        const paid = this.hasPaidOnSpotTarget && this.paidOnSpotTarget.checked;
        if (this.hasPaymentMethodTarget) {
            this.paymentMethodTarget.hidden = !paid;
        }
        if (this.hasDueInDaysWrapTarget) {
            this.dueInDaysWrapTarget.hidden = paid;
        }
        if (this.hasDueDateWrapTarget) {
            this.dueDateWrapTarget.hidden = paid;
        }
    }

    onIssueDateChange() {
        if (!this.hasDueInDaysTarget || !this.hasDueDateTarget || !this.hasDateOfIssueTarget) {
            return;
        }
        if (this.dateOfIssueTarget.value && this.dueInDaysTarget.value !== '') {
            this.dueDateTarget.value = addDays(this.dateOfIssueTarget.value, this.dueInDaysTarget.value);
        }
    }

    onDueDateChange() {
        if (!this.hasDueInDaysTarget || !this.hasDueDateTarget || !this.hasDateOfIssueTarget) {
            return;
        }
        const days = daysBetween(this.dateOfIssueTarget.value, this.dueDateTarget.value);
        if (days !== null) {
            this.dueInDaysTarget.value = days;
        }
    }

    onDueInDaysChange() {
        this.onIssueDateChange();
    }
}
