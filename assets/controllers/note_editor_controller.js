import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';

/*
 * Edits the notes of a calculation row in one shared dialog. A row keeps its
 * notes and their color in hidden fields and shows the first line as preview;
 * fields and preview are found by their data-note-field within the row's cell.
 */
export default class extends Controller {
    static targets = ['dialog', 'text', 'level', 'previous', 'previousBody'];

    open(event) {
        this.cell = event.currentTarget.closest('td');
        this.setText(this.field('text').value);
        this.levelTarget.value = this.field('level').value;
        this.showPrevious();
        this.modal ??= Modal.getOrCreateInstance(this.dialogTarget);
        this.dialogTarget.addEventListener('shown.bs.modal', () => {
            // the Markdown editor can only measure itself once the dialog is visible
            const editor = this.textTarget.easymde;
            editor ? (editor.codemirror.refresh(), editor.codemirror.focus()) : this.textTarget.focus();
        }, { once: true });
        this.dialogTarget.addEventListener('hidden.bs.modal', () => this.field('preview').focus(), { once: true });
        this.modal.show();
    }

    apply() {
        this.write(this.getText(), this.levelTarget.value);
        this.modal.hide();
    }

    // the notes of an estimate that upgrade-estimate takes over replace the row's
    takeEstimate({ detail: { row, text, level } }) {
        this.cell = row.querySelector('[data-note-editor-target="cell"]');
        this.write(text, level);
    }

    write(text, level) {
        this.field('text').value = text;
        this.field('level').value = level;

        // first line without Markdown marks, like the server renders the preview
        const firstLine = (text.split('\n').map((line) => line.trim()).find((line) => line) ?? '')
            .replace(/^([-*+]|\d+\.|#+|>)\s+/, '').replace(/[*_`~]/g, '');
        const preview = this.field('preview');
        preview.querySelector('.upgrade-note-text').textContent = firstLine || preview.dataset.emptyText;
        preview.classList.remove('upgrade-note-success', 'upgrade-note-warning', 'upgrade-note-danger');
        if (level) {
            preview.classList.add(`upgrade-note-${level}`);
        }
        preview.classList.toggle('upgrade-note-empty', !firstLine);
    }

    // a row a refresh changed: the notes of the previous version, collapsed, to merge them
    showPrevious() {
        const previous = this.field('previous');
        this.previousTarget.hidden = !previous;
        this.previousTarget.open = false;
        this.previousBodyTarget.replaceChildren(...(previous ? [previous.content.querySelector('div').cloneNode(true)] : []));
    }

    takePrevious() {
        const previous = this.field('previous')?.content.querySelector('textarea').value ?? '';
        const current = this.getText().trim();
        this.setText(current ? `${current}\n\n${previous}` : previous);
    }

    getText() {
        return this.textTarget.easymde?.value() ?? this.textTarget.value;
    }

    setText(text) {
        this.textTarget.easymde ? this.textTarget.easymde.value(text) : (this.textTarget.value = text);
    }

    field(name) {
        return this.cell.querySelector(`[data-note-field="${name}"]`);
    }
}
