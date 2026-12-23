import { Controller } from '@hotwired/stimulus';
import { foldText, rankMatches } from '../js/common/typeahead-match';

let sequence = 0;

/**
 * Turns a long <select> into a field that is searched by typing: any part of an option's text, in any order,
 * with or without diacritics. Enter, Tab or leaving the field takes the highlighted match.
 *
 * The select stays in the form, hidden, and keeps its name, value and change events, so the server and other
 * scripts see no difference. Without scripts it is still the plain select.
 */
export default class extends Controller {
    static values = { noResults: { type: String, default: '–' } };

    connect() {
        const select = this.element;
        if (!(select instanceof HTMLSelectElement) || select.multiple) {
            return;
        }
        const id = `${select.id || `select-typeahead-${++sequence}`}_typeahead`;

        this.input = document.createElement('input');
        this.input.type = 'text';
        this.input.id = id;
        // Styled as a select: the arrow says there is a list behind the field.
        this.input.className = 'form-select';
        this.input.classList.toggle('form-select-sm', select.classList.contains('form-select-sm'));
        this.input.classList.toggle('is-invalid', select.classList.contains('is-invalid'));
        this.input.autocomplete = 'off';
        this.input.spellcheck = false;
        this.input.disabled = select.disabled;
        this.input.setAttribute('autocapitalize', 'none');
        this.input.setAttribute('role', 'combobox');
        this.input.setAttribute('aria-autocomplete', 'list');
        this.input.setAttribute('aria-expanded', 'false');
        this.input.setAttribute('aria-controls', `${id}_list`);
        for (const name of ['aria-label', 'aria-describedby', 'aria-invalid']) {
            if (select.hasAttribute(name)) {
                this.input.setAttribute(name, select.getAttribute(name));
            }
        }

        this.list = document.createElement('ul');
        this.list.id = `${id}_list`;
        this.list.className = 'typeahead-menu dropdown-menu';
        this.list.setAttribute('role', 'listbox');

        this.wrapper = document.createElement('div');
        this.wrapper.className = 'typeahead';
        this.wrapper.append(this.input, this.list);
        select.before(this.wrapper);
        select.hidden = true;

        this.label = select.id ? document.querySelector(`label[for="${CSS.escape(select.id)}"]`) : null;
        if (this.label) {
            this.label.htmlFor = id;
        }

        this.matches = [];
        this.active = -1;
        this.dirty = false;
        this.readOptions();
        this.showSelected();

        this.input.addEventListener('input', () => {
            this.dirty = true;
            this.open();
        });
        this.input.addEventListener('focus', () => this.input.select());
        this.input.addEventListener('click', () => {
            if (!this.isOpen) {
                this.input.select();
                this.open();
            }
        });
        this.input.addEventListener('keydown', (event) => this.onKeydown(event));
        this.input.addEventListener('blur', () => this.leave());
        // Keeps the focus in the field while an option is clicked or the list is scrolled.
        this.list.addEventListener('mousedown', (event) => event.preventDefault());
        this.list.addEventListener('click', (event) => {
            const item = event.target.closest('[data-index]');
            if (item) {
                this.commit(Number(item.dataset.index));
            }
        });
        this.onSelectChange = () => {
            if (!this.dirty) {
                this.showSelected();
            }
        };
        select.addEventListener('change', this.onSelectChange);
    }

    disconnect() {
        if (!this.wrapper) {
            return;
        }
        this.element.removeEventListener('change', this.onSelectChange);
        if (this.label) {
            this.label.htmlFor = this.element.id;
        }
        this.wrapper.remove();
        this.wrapper = null;
        this.element.hidden = false;
    }

    get isOpen() {
        return this.list.classList.contains('show');
    }

    readOptions() {
        this.options = [...this.element.options].filter((option) => !option.disabled);
        this.labels = this.options.map((option) => option.text.trim().normalize('NFC'));
        this.folded = this.labels.map(foldText);
    }

    showSelected() {
        this.input.value = this.element.selectedOptions[0]?.text.trim() ?? '';
        this.dirty = false;
        // Still in the field: whatever is typed next replaces the text, as it does on entering the field.
        if (document.activeElement === this.input) {
            this.input.select();
        }
    }

    open() {
        if (this.options.length !== [...this.element.options].filter((option) => !option.disabled).length) {
            this.readOptions();
        }
        const query = this.dirty ? this.input.value : '';
        this.matches = rankMatches(this.folded, query);

        const items = this.matches.map((match, position) => {
            const item = document.createElement('li');
            item.id = `${this.list.id}_${position}`;
            item.className = 'dropdown-item';
            item.dataset.index = String(position);
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', 'false');
            item.append(...this.highlighted(this.labels[match.index], match.ranges));
            return item;
        });
        if (items.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'dropdown-item disabled';
            empty.setAttribute('role', 'presentation');
            empty.textContent = this.noResultsValue;
            items.push(empty);
        }
        this.list.replaceChildren(...items);
        this.list.classList.add('show');
        this.input.setAttribute('aria-expanded', 'true');

        // What was typed points at its best match; an untouched field points at the option it holds.
        const selected = this.matches.findIndex((match) => this.options[match.index] === this.element.selectedOptions[0]);
        this.setActive(query.trim() ? Math.min(0, this.matches.length - 1) : selected);
    }

    close() {
        this.list.classList.remove('show');
        this.list.replaceChildren();
        this.input.setAttribute('aria-expanded', 'false');
        this.input.removeAttribute('aria-activedescendant');
        this.matches = [];
        this.active = -1;
    }

    highlighted(label, ranges) {
        const nodes = [];
        let at = 0;
        for (const [start, end] of ranges) {
            if (start > at) {
                nodes.push(label.slice(at, start));
            }
            const mark = document.createElement('mark');
            mark.textContent = label.slice(start, end);
            nodes.push(mark);
            at = end;
        }
        nodes.push(label.slice(at) || (at === 0 ? '\u00a0' : ''));
        return nodes;
    }

    setActive(position) {
        this.list.children[this.active]?.classList.remove('active');
        this.list.children[this.active]?.setAttribute('aria-selected', 'false');
        this.active = position;
        const item = position >= 0 ? this.list.children[position] : null;
        if (!item) {
            this.active = -1;
            this.input.removeAttribute('aria-activedescendant');
            return;
        }
        item.classList.add('active');
        item.setAttribute('aria-selected', 'true');
        this.input.setAttribute('aria-activedescendant', item.id);
        // Scrolls the list only; scrollIntoView() could move the page as well.
        if (item.offsetTop < this.list.scrollTop) {
            this.list.scrollTop = item.offsetTop;
        } else if (item.offsetTop + item.offsetHeight > this.list.scrollTop + this.list.clientHeight) {
            this.list.scrollTop = item.offsetTop + item.offsetHeight - this.list.clientHeight;
        }
    }

    onKeydown(event) {
        switch (event.key) {
            case 'ArrowDown':
            case 'ArrowUp': {
                event.preventDefault();
                if (!this.isOpen) {
                    this.open();
                    return;
                }
                if (this.matches.length === 0) {
                    return;
                }
                const step = event.key === 'ArrowDown' ? 1 : -1;
                const next = this.active === -1 && step === -1 ? this.matches.length - 1 : this.active + step;
                this.setActive((next + this.matches.length) % this.matches.length);
                break;
            }
            case 'Enter':
                // An open list takes Enter for itself, so picking a match does not submit the form.
                if (this.isOpen) {
                    event.preventDefault();
                    this.commit(this.active);
                }
                break;
            case 'Escape':
                if (this.isOpen) {
                    // Closes the list only, not the dialog the field may be in.
                    event.preventDefault();
                    event.stopPropagation();
                    this.close();
                    this.showSelected();
                }
                break;
            case 'Tab':
                if (this.isOpen && this.dirty) {
                    this.commit(this.active);
                }
                break;
            default:
        }
    }

    leave() {
        if (this.isOpen && this.dirty) {
            this.commit(this.active);
            return;
        }
        this.close();
        this.showSelected();
    }

    /** Takes the match at this place in the list; without one the field goes back to what it held. */
    commit(position) {
        const option = this.options[this.matches[position]?.index];
        this.close();
        if (option && option !== this.element.selectedOptions[0]) {
            this.dirty = false;
            this.element.value = option.value;
            this.element.dispatchEvent(new Event('input', { bubbles: true }));
            this.element.dispatchEvent(new Event('change', { bubbles: true }));
        }
        this.showSelected();
    }
}
