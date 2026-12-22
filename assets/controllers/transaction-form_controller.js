import { Controller } from '@hotwired/stimulus';

// Option texts start with the account number ("110 - Transakcijski račun").
function selectByNumber(select, number) {
    const option = [...select.options].find((item) => item.text.trim().split(/[\s-]/)[0] === number);
    if (option) {
        select.value = option.value;
    }
    return Boolean(option);
}

export default class extends Controller {
    static targets = ['preset', 'debit', 'credit', 'description', 'missing'];

    applyPreset() {
        const option = this.presetTarget.selectedOptions[0];
        if (!option || !option.dataset.debit) {
            this.showMissing(false);
            return;
        }
        const foundDebit = selectByNumber(this.debitTarget, option.dataset.debit);
        const foundCredit = selectByNumber(this.creditTarget, option.dataset.credit);
        this.descriptionTarget.value = option.dataset.description;
        this.showMissing(!foundDebit || !foundCredit);
    }

    showMissing(missing) {
        if (this.hasMissingTarget) {
            this.missingTarget.hidden = !missing;
        }
    }
}
