import { Controller } from '@hotwired/stimulus';
import {
    hideModal,
    localToday,
    notify,
    openActionModal,
    postForm,
    showFieldError,
    showModalError,
    uiMessage,
} from '../js/common/modal-action';

export default class extends Controller {
    static values = {
        issueUrl: { type: String, default: '/dashboard/invoice/issue' },
        payUrl: { type: String, default: '/dashboard/invoice/pay' },
        cancelUrl: { type: String, default: '/dashboard/invoice/cancel' },
        rejectUrl: { type: String, default: '/dashboard/incomingInvoice/reject' },
        sendUrl: { type: String, default: '/dashboard/invoice/send' },
        showPrefix: { type: String, default: 'invoice' },
    };

    issue(event) {
        event.stopPropagation();
        this.openDateModal('issue', this.issueUrlValue, event.currentTarget.value);
    }

    pay(event) {
        event.stopPropagation();
        this.openDateModal('pay', this.payUrlValue, event.currentTarget.value);
    }

    cancel(event) {
        event.stopPropagation();
        this.openReasonModal('cancelReasonModal', 'cancelReason', 'submitCancel', this.cancelUrlValue, event.currentTarget.value);
    }

    reject(event) {
        event.stopPropagation();
        this.openReasonModal('rejectReasonModal', 'rejectReason', 'submitReject', this.rejectUrlValue, event.currentTarget.value);
    }

    // The dashboard shows several lists, each with its own copy of the dialogs:
    // use the one that belongs to this list before falling back to the page's.
    find(id) {
        return this.element.querySelector(`#${id}`) ?? document.getElementById(id);
    }

    openDateModal(mode, url, id) {
        const modal = this.find('dateModal');
        if (!modal) {
            return;
        }
        const dateInput = modal.querySelector('#modalDate');
        const submit = modal.querySelector('#submitDate');
        const title = modal.querySelector('.modal-title');
        const method = modal.querySelector('#modalPaymentMethod');
        const bankCost = modal.querySelector('#modalBankCost');

        if (title && modal.dataset[`${mode}Title`]) {
            title.textContent = modal.dataset[`${mode}Title`];
        }
        modal.querySelectorAll('[data-pay-only]').forEach((element) => {
            element.hidden = mode !== 'pay';
        });
        if (dateInput) {
            dateInput.value = localToday();
        }
        if (bankCost) {
            bankCost.value = '0';
        }

        openActionModal(modal, submit, async () => {
            if (dateInput && !dateInput.value) {
                showModalError(modal, uiMessage('dateRequiredMessage', 'Enter a date.'));
                return false;
            }
            const payload = { id, date: dateInput?.value ?? '' };
            if (mode === 'pay') {
                if (method) {
                    payload.mode = method.value;
                }
                if (bankCost) {
                    payload.bankCost = bankCost.value || '0';
                }
            }
            await postForm(url, payload);
            hideModal(modal);
            window.location.reload();
            return true;
        });
    }

    openReasonModal(modalId, reasonId, submitId, url, id) {
        const modal = this.find(modalId);
        if (!modal) {
            return;
        }
        const reason = modal.querySelector(`#${reasonId}`);
        const submit = modal.querySelector(`#${submitId}`);
        if (reason) {
            reason.value = '';
        }

        openActionModal(modal, submit, async () => {
            const text = reason?.value.trim() ?? '';
            if (text === '') {
                showFieldError(reason, uiMessage('reasonRequiredMessage', 'Enter a reason.'));
                return false;
            }
            await postForm(url, { id, reason: text });
            hideModal(modal);
            window.location.reload();
            return true;
        }, { focus: reason });
    }

    send(event) {
        event.stopPropagation();
        const invId = event.currentTarget.value || event.currentTarget.id;
        const emailModal = document.getElementById('emailModal');
        const sendEmailBtn = document.getElementById('sendEmailBtn');
        if (!emailModal || !sendEmailBtn) {
            notify(uiMessage('errorMessage', 'The action could not be completed.'));
            return;
        }
        const toInput = document.getElementById('emailInput');

        openActionModal(emailModal, sendEmailBtn, async () => {
            const to = toInput?.value.trim() ?? '';
            const cc = document.getElementById('ccInput')?.value ?? '';
            if (to === '') {
                showFieldError(toInput, uiMessage('recipientRequiredMessage', 'Enter a recipient.'));
                return false;
            }
            const response = await postForm(this.sendUrlValue, {
                id: invId,
                email: to,
                cc,
                subject: document.getElementById('subjectInput')?.value ?? '',
                body: document.getElementById('bodyInput')?.value ?? '',
            });
            const data = await response.json();
            const result = data?.[0];
            if (result?.status !== 'ok') {
                const detail = result?.data?.[0] ?? '';
                showModalError(emailModal, [uiMessage('sendFailedMessage', 'The invoice was not sent.'), detail].filter(Boolean).join(' '));
                return false;
            }
            hideModal(emailModal);
            notify(result.data[0], result.partnerNeedsUpdate ? this.partnerUpdatePrompt(result, to, cc) : null);
            return true;
        }, { focus: toInput });
    }

    partnerUpdatePrompt(result, to, cc) {
        const extra = document.createElement('div');
        extra.className = 'mt-3';
        const hint = document.createElement('p');
        hint.className = 'mb-2';
        hint.textContent = result.partnerUpdateHint ?? '';
        extra.append(hint);

        const save = document.createElement('button');
        save.type = 'button';
        save.className = 'btn btn-sm btn-success me-2';
        save.textContent = result.saveOnPartner ?? 'Save';
        save.addEventListener('click', async () => {
            save.disabled = true;
            try {
                const mergeResponse = await postForm(result.mergeUrl, { to: result.to ?? to, cc: result.cc ?? cc });
                const mergeData = await mergeResponse.json();
                if (mergeData.status !== 'ok') {
                    throw new Error(mergeData?.data?.[0] ?? '');
                }
                hideModal(document.getElementById('notificationModal'));
            } catch (error) {
                save.disabled = false;
                hint.className = 'mb-2 text-danger';
                hint.textContent = [uiMessage('errorMessage', 'The action could not be completed.'), error.message].filter(Boolean).join(' ');
            }
        });
        extra.append(save);

        const edit = document.createElement('a');
        edit.className = 'btn btn-sm btn-outline-primary';
        edit.href = result.editUrl;
        edit.textContent = result.editPartnerEmails ?? 'Edit';
        extra.append(edit);

        return extra;
    }

    openRow(event) {
        if (event.target.closest('a, button, input, .list-card-actions, .item-actions')) {
            return;
        }
        const id = event.currentTarget.dataset.id;
        if (!id) {
            return;
        }
        window.location = `/dashboard/${this.showPrefixValue}/${id}/show`;
    }
}
