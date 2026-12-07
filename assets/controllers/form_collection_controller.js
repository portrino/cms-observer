import { Controller } from '@hotwired/stimulus';

/*
 * Adds, removes and reorders rows of a Symfony CollectionType. New rows come
 * from the prototype in a <template>, with "__name__" replaced by a fresh index.
 * Rows are moved by dragging their handle, or with the arrow keys on it.
 * Moving only changes the DOM, so every row's hidden position field carries
 * the new order; the server sorts by it. Collections of the same group take
 * each other's rows.
 */
// the row being dragged and the group of its collection, shared by all collections
let dragged = null;

export default class extends Controller {
    static targets = ['rows', 'prototype', 'position'];
    static values = { index: Number, group: String, name: String, id: String };

    connect() {
        this.renumber();
    }

    add() {
        this.rowsTarget.insertAdjacentHTML('beforeend', this.prototypeTarget.innerHTML.replace(/__name__/g, this.indexValue++));
        this.renumber();
        this.rowsTarget.lastElementChild.querySelector('input:not([type=hidden])')?.focus();
    }

    remove(event) {
        this.row(event).remove();
        this.renumber();
    }

    // only the handle makes a row draggable, so text in its inputs can still be selected
    grab(event) {
        this.row(event).draggable = true;
    }

    dragStart(event) {
        dragged = { row: this.row(event), group: this.groupValue };
        dragged.row.classList.add('upgrade-dragging');
        event.dataTransfer.effectAllowed = 'move';
    }

    dragOver(event) {
        if (dragged?.group !== this.groupValue) {
            return;
        }
        const over = this.row(event);
        if (over) {
            event.preventDefault();
            if (over !== dragged.row) {
                const { top, height } = over.getBoundingClientRect();
                event.clientY < top + height / 2 ? over.before(dragged.row) : over.after(dragged.row);
            }
        } else if (this.rowsTarget.children.length === 0) {
            // an empty collection has no row to aim at: anywhere on its card
            event.preventDefault();
            this.rowsTarget.append(dragged.row);
        }
    }

    drop(event) {
        if (dragged) {
            event.preventDefault();
        }
    }

    // bubbles from where the row is now, so this is the controller of its new collection
    dragEnd() {
        if (!dragged) {
            return;
        }
        const { row } = dragged;
        dragged = null;
        row.classList.remove('upgrade-dragging');
        row.draggable = false;
        this.adopt(row);
    }

    key(event) {
        const row = this.row(event);
        const handle = event.currentTarget;
        const up = event.key === 'ArrowUp';
        if (!up && event.key !== 'ArrowDown') {
            return;
        }
        const sibling = up ? row.previousElementSibling : row.nextElementSibling;
        // beyond the first or last row: on to the neighboring collection of the group
        const collection = sibling ? this : this.neighbor(up ? -1 : 1);
        if (!collection) {
            return;
        }
        if (sibling) {
            up ? sibling.before(row) : sibling.after(row);
        } else {
            up ? collection.rowsTarget.append(row) : collection.rowsTarget.prepend(row);
        }
        event.preventDefault();
        collection.adopt(row);
        handle.focus();
    }

    neighbor(offset) {
        const group = [...document.querySelectorAll(`[data-form-collection-group-value="${this.groupValue}"]`)];
        const element = group[group.indexOf(this.element) + offset];

        return element && this.application.getControllerForElementAndIdentifier(element, 'form-collection');
    }

    // a row from another collection gets the field names and ids of this one
    adopt(row) {
        const position = row.querySelector('[data-form-collection-target="position"]');
        if (!position.name.startsWith(`${this.nameValue}[`)) {
            const index = this.indexValue++;
            const name = [position.name.replace(/\[position\]$/, ''), `${this.nameValue}[${index}]`];
            const id = [position.id.replace(/_position$/, ''), `${this.idValue}_${index}`];
            for (const [attribute, [from, to]] of Object.entries({ name, id, for: id, 'aria-describedby': id })) {
                row.querySelectorAll(`[${attribute}^="${from}"]`).forEach((element) => {
                    element.setAttribute(attribute, to + element.getAttribute(attribute).slice(from.length));
                });
            }
        }
        this.renumber();
    }

    row(event) {
        return event.target.closest?.('[data-form-collection-row]');
    }

    renumber() {
        this.positionTargets.forEach((input, position) => { input.value = position; });
        // rows were added, removed or moved, e.g. for the section sums
        this.dispatch('changed');
    }
}
