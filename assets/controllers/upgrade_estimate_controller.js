import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';

/*
 * Compares a package row with the estimates of other projects (templates with
 * data-estimate in the row's hint) in one shared dialog, and takes the chosen one
 * over: its hours here, its notes, if wanted, through note-editor#takeEstimate.
 */
export default class extends Controller {
    static targets = ['dialog', 'package', 'choice', 'select', 'project', 'rows'];

    open(event) {
        this.row = event.currentTarget.closest('tr');
        this.estimates = [...this.row.querySelectorAll('template[data-estimate]')];
        this.packageTarget.textContent = this.input('label').value;
        this.selectTarget.replaceChildren(...this.estimates.map((estimate, index) => new Option(estimate.dataset.label, index)));
        this.choiceTarget.hidden = this.estimates.length < 2;
        this.show();
        this.modal ??= Modal.getOrCreateInstance(this.dialogTarget);
        this.shown = false;
        this.dialogTarget.addEventListener('shown.bs.modal', () => { this.shown = true; }, { once: true });
        this.dialogTarget.addEventListener('hidden.bs.modal', () => this.row.querySelector('.upgrade-estimate button')?.focus(), { once: true });
        this.modal.show();
    }

    show() {
        const estimate = this.chosen();
        this.projectTarget.textContent = estimate.dataset.project;
        this.projectTarget.href = estimate.dataset.url;
        const current = {
            minHours: this.input('minHours').value,
            maxHours: this.input('maxHours').value,
            installedVersion: this.input('installedVersion').value,
            targetVersion: this.input('targetVersion').value,
            status: this.input('status').selectedOptions[0]?.text ?? '',
            notes: this.input('notes').value,
        };
        for (const row of this.rowsTarget.rows) {
            const field = row.dataset.field;
            const values = [current[field], field === 'notes' ? this.notesOf(estimate) : estimate.dataset[field]];
            if (field === 'notes') {
                row.cells[1].replaceChildren(this.note(this.currentNotesHtml(current.notes), this.input('noteLevel').value));
                row.cells[2].replaceChildren(this.note(estimate.content.querySelector('div').cloneNode(true).childNodes, estimate.dataset.level));
            } else {
                values.forEach((value, index) => { row.cells[index + 1].textContent = value || '–'; });
            }
            const [ours, theirs] = values.map((value) => (value ?? '').trim());
            const same = ours === theirs || (field.endsWith('Hours') && parseFloat(ours) === parseFloat(theirs));
            row.classList.toggle('upgrade-estimate-differs', !same);
        }
    }

    // notes in their color, rendered like in the note dialog
    note(content, level) {
        const note = document.createElement('div');
        note.className = `upgrade-previous-note${level ? ` upgrade-note-${level}` : ''}`;
        typeof content === 'string' ? (note.innerHTML = content) : note.append(...content);

        return note;
    }

    // the row's notes as they are in the form, by the Markdown renderer of the note editor
    currentNotesHtml(text) {
        if (!text) {
            return '–';
        }
        const renderer = document.querySelector('[data-note-editor-target="text"]')?.easymde;
        if (renderer) {
            return renderer.markdown(text);
        }
        const plain = document.createElement('div');
        plain.textContent = text;

        return plain.innerHTML;
    }

    // with or without its notes
    take({ params: { notes } }) {
        const estimate = this.chosen();
        for (const bound of ['minHours', 'maxHours']) {
            const input = this.input(bound);
            input.value = estimate.dataset[bound];
            // setting the value doesn't fire it, the sums listen for it
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (notes) {
            this.dispatch('take', { detail: { row: this.row, text: this.notesOf(estimate), level: estimate.dataset.level } });
        }
        this.row.querySelector('.upgrade-estimate').remove();
        this.row.classList.remove('upgrade-estimate-row');
        this.dialogTarget.addEventListener('hidden.bs.modal', () => this.input('minHours').focus(), { once: true });
        // Bootstrap ignores hiding while the dialog still fades in
        this.shown ? this.modal.hide() : this.dialogTarget.addEventListener('shown.bs.modal', () => this.modal.hide(), { once: true });
    }

    chosen() {
        return this.estimates[this.selectTarget.value] ?? this.estimates[0];
    }

    notesOf(estimate) {
        return estimate.content.querySelector('textarea').value;
    }

    input(field) {
        return this.row.querySelector(`[name$="[${field}]"]`);
    }
}
