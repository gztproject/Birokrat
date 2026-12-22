import { Controller } from '@hotwired/stimulus';
import { hideModal, localToday, openActionModal, postForm, showModalError, uiMessage } from '../js/common/modal-action';

export default class extends Controller {
    static values = { url: String };

    bookVisible() {
        const params = new URLSearchParams(window.location.search);
        const modal = document.getElementById('dateModal');
        if (!modal) {
            return;
        }
        const dateInput = modal.querySelector('#modalDate');
        const submit = modal.querySelector('#submitDate');
        if (dateInput) {
            dateInput.value = localToday();
        }

        openActionModal(modal, submit, async () => {
            if (dateInput && !dateInput.value) {
                showModalError(modal, uiMessage('dateRequiredMessage', 'Enter a date.'));
                return false;
            }
            await postForm(this.urlValue, {
                dateFrom: params.get('dateFrom') ?? '',
                dateTo: params.get('dateTo') ?? '',
                booked: params.get('booked') ?? '',
                unbooked: params.get('unbooked') ?? '',
                date: dateInput?.value ?? '',
            });
            hideModal(modal);
            window.location.reload();
            return true;
        });
    }
}
