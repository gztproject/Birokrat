import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';

/**
 * Asks before a form marked data-confirmation is submitted.
 *
 * Lives on <body>; the dialog is #confirmationModal (or the id named in the
 * form's data-confirmation-modal), and its confirm button calls confirm#confirm.
 */
export default class extends Controller {
    connect() {
        this.pendingForm = null;
        this.confirmed = false;
    }

    intercept(event) {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirmation')) {
            return;
        }
        if (this.confirmed) {
            this.confirmed = false;
            return;
        }
        const modal = document.getElementById(form.dataset.confirmationModal || 'confirmationModal');
        if (!modal) {
            // Without a dialog to ask in, fall back to the browser's own question.
            if (!window.confirm(form.dataset.confirmationMessage || '')) {
                event.preventDefault();
            }
            return;
        }
        event.preventDefault();
        this.pendingForm = form;
        this.pendingSubmitter = event.submitter ?? null;
        Modal.getOrCreateInstance(modal).show();
    }

    confirm() {
        const form = this.pendingForm;
        if (!form) {
            return;
        }
        this.pendingForm = null;
        this.confirmed = true;
        // requestSubmit keeps the clicked button's name/value and runs validation,
        // which a bare submit() would skip.
        if (this.pendingSubmitter && form.contains(this.pendingSubmitter)) {
            form.requestSubmit(this.pendingSubmitter);
        } else {
            form.requestSubmit();
        }
        form.querySelectorAll('[type="submit"]').forEach((button) => {
            button.setAttribute('disabled', 'disabled');
        });
    }
}
