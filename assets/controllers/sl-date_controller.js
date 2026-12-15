import { Controller } from '@hotwired/stimulus';
import { isoToSlDate, slDateToIso } from '../js/common/format';

export default class extends Controller {
    static targets = ['display', 'native', 'icon'];

    static values = { invalid: String };

    connect() {
        this.updatingFromDisplay = false;
        this.openingPicker = false;
        this.hookNativeValue();
        this.labelDisplay();
        this.syncFromNative();
        this.isoAtFocus = this.nativeTarget.value;
    }

    hookNativeValue() {
        const native = this.nativeTarget;
        const descriptor = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
        const controller = this;

        Object.defineProperty(native, 'value', {
            configurable: true,
            enumerable: descriptor.enumerable,
            get() {
                return descriptor.get.call(this);
            },
            set(value) {
                descriptor.set.call(this, value);
                if (!controller.updatingFromDisplay) {
                    controller.syncFromNative();
                }
            },
        });
    }

    // The visible text input has no <label for>; borrow the native input's
    // label and help/error ids so screen readers announce the field.
    labelDisplay() {
        const native = this.nativeTarget;
        const label = native.id ? document.querySelector(`label[for="${CSS.escape(native.id)}"]`) : null;
        if (label && !this.displayTarget.hasAttribute('aria-label')) {
            this.displayTarget.setAttribute('aria-label', label.textContent.trim());
        }
        const describedBy = native.getAttribute('aria-describedby');
        if (describedBy) {
            this.displayTarget.setAttribute('aria-describedby', describedBy);
        }
        if (native.required) {
            this.displayTarget.setAttribute('aria-required', 'true');
        }
    }

    setInvalid(invalid) {
        this.displayTarget.setCustomValidity(invalid ? (this.invalidValue || 'Invalid date') : '');
        const shown = invalid || this.nativeTarget.classList.contains('is-invalid');
        this.displayTarget.classList.toggle('is-invalid', shown);
        this.displayTarget.setAttribute('aria-invalid', shown ? 'true' : 'false');
    }

    syncFromNative() {
        if (!this.hasDisplayTarget || !this.hasNativeTarget) {
            return;
        }
        this.displayTarget.value = isoToSlDate(this.nativeTarget.value);
        this.setInvalid(false);
        this.displayTarget.disabled = this.nativeTarget.disabled;
        this.displayTarget.readOnly = this.nativeTarget.readOnly;
        if (this.hasIconTarget) {
            this.iconTarget.disabled = this.nativeTarget.disabled || this.nativeTarget.readOnly;
        }
    }

    onDisplayFocus() {
        this.isoAtFocus = this.nativeTarget.value;
    }

    onDisplayInput() {
        if (this.displayTarget.validationMessage !== '') {
            this.setInvalid(false);
        }
        const iso = slDateToIso(this.displayTarget.value);
        if (!iso || iso === this.nativeTarget.value) {
            return;
        }
        this.updatingFromDisplay = true;
        this.nativeTarget.value = iso;
        this.updatingFromDisplay = false;
    }

    onDisplayBlur() {
        const typed = this.displayTarget.value.trim();
        const iso = slDateToIso(typed);
        if (typed !== '' && iso === '') {
            // Keep what was typed so it can be corrected, and block submit
            // until it is: silently restoring the old date hides the mistake.
            this.setInvalid(true);
            return;
        }
        this.updatingFromDisplay = true;
        this.nativeTarget.value = iso;
        this.updatingFromDisplay = false;
        this.syncFromNative();
        if (iso === this.isoAtFocus) {
            return;
        }
        this.nativeTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.nativeTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    onDisplayKeydown(event) {
        if (event.key !== 'ArrowDown' || !event.altKey) {
            return;
        }
        this.openPicker(event);
    }

    onNativeFocus() {
        if (this.openingPicker || !this.hasDisplayTarget || this.displayTarget.disabled) {
            return;
        }
        this.displayTarget.focus();
    }

    onNativeChange() {
        this.syncFromNative();
    }

    openPicker(event) {
        event?.preventDefault();
        const native = this.nativeTarget;
        if (native.disabled || native.readOnly) {
            return;
        }

        this.openingPicker = true;
        try {
            if (typeof native.showPicker === 'function') {
                native.showPicker();
                return;
            }
            native.focus();
        } catch {
            this.openingPicker = false;
            if (!this.displayTarget.disabled) {
                this.displayTarget.focus();
            }
        } finally {
            window.setTimeout(() => {
                this.openingPicker = false;
            }, 0);
        }
    }
}
