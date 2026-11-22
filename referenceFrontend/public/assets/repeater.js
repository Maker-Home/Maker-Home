// Rows a person adds and removes in place (docs/design.md SEC-18; the kit's list of like rows,
// resources/views/components/repeater.blade.php). A list marked data-mh-repeater holds its rows, each
// marked data-mh-repeater-row with a Remove button marked data-mh-repeater-remove, a <template> of one
// empty row, and a button "+ Add <thing>" marked data-mh-repeater-add. Every page loads this file, so a
// list works on a page of its own and in the modal alike. Add copies the empty row in under the last, its
// place written in for the template's mark in each field's name, id and label, and puts the focus on its
// first field; Remove takes its row out, puts the focus on the row after it, or on Add, and leaves one
// empty row where it took the last. With script off both are buttons of the form that send it back, and
// the server draws it again with one row more or one row less. Nothing is built from text: the row is a
// copy of the template's nodes. It keeps nothing and talks to no address.
'use strict';

(() => {
    /** The mark the template writes where a row's place goes (App\Support\Kit\Repeater::PLACE). */
    const PLACE = '__place__';

    /** The attributes that carry a row's place. */
    const NAMED = ['name', 'id', 'for', 'aria-describedby', 'data-mh-shown-when', 'value'];

    /** What can hold the focus in a row. */
    const FOCUSABLE = 'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])';

    /**
     * Add one empty row under the last, from the list's template.
     *
     * @param {HTMLElement} list The list.
     * @returns {HTMLElement|null} The row added; null where the list has no template.
     */
    const addRow = (list) => {
        const template = list.querySelector(':scope > template[data-mh-repeater-template]');
        const rows = list.querySelector(':scope > [data-mh-repeater-rows]');
        if (!(template instanceof HTMLTemplateElement) || !rows) {
            return null;
        }
        const place = Number(list.getAttribute('data-mh-repeater-next')) || 0;
        list.setAttribute('data-mh-repeater-next', String(place + 1));
        const copy = template.content.cloneNode(true);
        for (const element of copy.querySelectorAll('*')) {
            for (const attribute of NAMED) {
                const value = element.getAttribute(attribute);
                if (value !== null && value.includes(PLACE)) {
                    element.setAttribute(attribute, value.split(PLACE).join(String(place)));
                }
            }
        }
        const row = copy.querySelector('[data-mh-repeater-row]');
        rows.append(copy);

        return row instanceof HTMLElement ? row : null;
    };

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const button = target ? target.closest('[data-mh-repeater-add], [data-mh-repeater-remove]') : null;
        const list = button ? button.closest('[data-mh-repeater]') : null;
        if (!button || !list || event.defaultPrevented) {
            return;
        }
        event.preventDefault();
        if (button.hasAttribute('data-mh-repeater-add')) {
            const row = addRow(list);
            const field = row ? row.querySelector(FOCUSABLE) : null;
            if (field instanceof HTMLElement) {
                field.focus();
            }
            return;
        }
        const row = button.closest('[data-mh-repeater-row]');
        if (!row) {
            return;
        }
        let next = row.nextElementSibling;
        row.remove();
        if (!list.querySelector('[data-mh-repeater-row]')) {
            next = addRow(list);
        }
        const field = next ? next.querySelector(FOCUSABLE) : list.querySelector(':scope > [data-mh-repeater-add]');
        if (field instanceof HTMLElement) {
            field.focus();
        }
    });
})();
