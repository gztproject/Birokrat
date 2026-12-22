import { Modal } from 'bootstrap';

/** Today's date as YYYY-MM-DD in the browser's own time zone (toISOString() is UTC and is a day behind just after midnight). */
export function localToday() {
    const now = new Date();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');
    return `${now.getFullYear()}-${month}-${day}`;
}

/** Translated fallback texts live on the shared notification modal so every script reads the same ones. */
export function uiMessage(name, fallback = '') {
    return document.getElementById('notificationModal')?.dataset[name] || fallback;
}

export function notify(message, extra) {
    const body = document.getElementById('notificationBody');
    const modal = document.getElementById('notificationModal');
    if (body) {
        body.replaceChildren();
        const text = document.createElement('p');
        text.className = 'mb-0';
        text.textContent = message;
        body.append(text);
        if (extra) {
            body.append(extra);
        }
    }
    if (modal) {
        Modal.getOrCreateInstance(modal).show();
    }
}

export async function postForm(url, payload) {
    const response = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
        body: new URLSearchParams(payload),
    });
    if (!response.ok) {
        throw await responseError(response);
    }
    return response;
}

/**
 * A refusal the server explains (JSON with a `message`, e.g. an organization
 * without booking accounts) keeps that explanation, and the link to where it
 * can be put right, so the dialog can show them instead of a generic failure.
 */
async function responseError(response) {
    const error = new Error(response.statusText || String(response.status));
    if ((response.headers.get('Content-Type') ?? '').includes('json')) {
        try {
            const body = await response.json();
            if (typeof body?.message === 'string' && body.message !== '') {
                error.userMessage = body.message;
                if (typeof body.settingsUrl === 'string' && body.settingsUrl.startsWith('/')) {
                    error.link = { url: body.settingsUrl, label: body.settingsLabel || body.settingsUrl };
                }
            }
        } catch {
            // Not JSON after all: the generic message will do.
        }
    }
    return error;
}

function errorBox(modal) {
    let box = modal.querySelector('[data-modal-error]');
    if (!box) {
        box = document.createElement('div');
        box.className = 'alert alert-danger';
        box.setAttribute('role', 'alert');
        box.setAttribute('data-modal-error', '');
        box.hidden = true;
        modal.querySelector('.modal-body')?.prepend(box);
    }
    return box;
}

export function showModalError(modal, message, link) {
    const box = errorBox(modal);
    box.textContent = message;
    if (link) {
        const anchor = document.createElement('a');
        anchor.className = 'alert-link';
        anchor.href = link.url;
        anchor.textContent = link.label;
        box.append(' ', anchor);
    }
    box.hidden = false;
}

export function clearModalError(modal) {
    const box = modal.querySelector('[data-modal-error]');
    if (box) {
        box.hidden = true;
        box.textContent = '';
    }
    modal.querySelectorAll('.is-invalid').forEach((field) => field.classList.remove('is-invalid'));
}

/** Mark one field as wrong, with its message right under it. */
export function showFieldError(field, message) {
    field.classList.add('is-invalid');
    let feedback = field.parentElement.querySelector('.invalid-feedback');
    if (!feedback) {
        feedback = document.createElement('div');
        feedback.className = 'invalid-feedback';
        field.after(feedback);
    }
    feedback.textContent = message;
    field.focus();
}

/**
 * Open a modal whose confirm button runs `action`.
 *
 * The handler is assigned, not added: opening the dialog again replaces what an
 * earlier, dismissed opening left behind, so one click can only ever act on the
 * record the dialog is showing now. `action` returns false to keep the dialog
 * open (a field needs fixing); a thrown error is shown inside the dialog, in
 * the server's own words when it gave any.
 */
export function openActionModal(modal, button, action, { focus } = {}) {
    clearModalError(modal);
    button.disabled = false;
    button.onclick = async (event) => {
        event.preventDefault();
        // A field the browser already holds invalid (a mistyped date keeps the last valid
        // value underneath) must stop the action, not be passed over.
        if ([...modal.querySelectorAll('form')].some((form) => !form.reportValidity())) {
            return;
        }
        clearModalError(modal);
        button.disabled = true;
        try {
            if (await action() === false) {
                button.disabled = false;
            }
        } catch (error) {
            showModalError(modal, error?.userMessage || uiMessage('errorMessage', 'The action could not be completed.'), error?.link);
            button.disabled = false;
        }
    };
    // Enter in a field would otherwise submit the bare <form> and reload the page.
    modal.querySelectorAll('form').forEach((form) => {
        form.onsubmit = (event) => {
            event.preventDefault();
            button.click();
        };
    });
    if (focus) {
        modal.addEventListener('shown.bs.modal', () => focus.focus(), { once: true });
    }
    Modal.getOrCreateInstance(modal).show();
}

export function hideModal(modal) {
    Modal.getOrCreateInstance(modal).hide();
}
