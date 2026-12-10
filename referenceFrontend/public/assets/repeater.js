// Rows a person adds and removes in place (docs/design.md SEC-18; the kit's list of like rows,
// resources/views/components/repeater.blade.php). A list marked data-mh-repeater holds its rows, each
// marked data-mh-repeater-row with a Remove button marked data-mh-repeater-remove, a <template> of one
// empty row, and a button "+ Add <thing>" marked data-mh-repeater-add. The rows stand in the element marked
// data-mh-repeater-rows: a <div> of block rows, or a <table> whose rows are each a <tbody>, read by their
// mark and never by the container's children, so a table's head is no row. Every page loads this file, so a
// list works on a page of its own and in the modal alike. Add copies the empty row in under the last, its
// place written in for the template's mark in each field's name, id and label, and puts the focus on its
// first field; Remove takes its row out, puts the focus on the row after it, or on Add, and leaves one
// empty row where it took the last. With script off both are buttons of the form that send it back, and
// the server draws it again with one row more or one row less. A list that takes no more than so many rows
// (data-mh-repeater-most) has Add disabled while it holds that many, described by the words marked
// data-mh-repeater-most-words, which show only then; an Add withheld for want of the permission
// (data-mh-repeater-withheld) stays disabled. Nothing is built from text: the row is a copy of the
// template's nodes. A list inside a row of another names its own mark (data-mh-repeater-mark), so the outer
// list's Add writes its place into the inner template's content too, and leaves the inner mark for the
// inner list's own Add; each list reads only its own rows. After each Add and Remove the list sends the
// event mh:rows-changed, which bubbles, for a script that works on its rows. It keeps nothing and talks to
// no address.
'use strict';

(() => {
    /** The mark the template writes where a row's place goes (App\Support\Kit\Repeater::PLACE). */
    const PLACE = '__place__';

    /** The attributes that carry a row's place. */
    const NAMED = ['name', 'id', 'for', 'aria-describedby', 'data-mh-shown-when', 'data-mh-camera', 'value'];

    /** What can hold the focus in a row. */
    const FOCUSABLE = 'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])';

    /**
     * Write a place in for a mark in the attributes of every element of a fragment, the content of each
     * template inside it among them, which a search of the fragment does not reach.
     *
     * @param {DocumentFragment|Element} root The fragment.
     * @param {string} mark The mark.
     * @param {string} place The place.
     */
    const writePlace = (root, mark, place) => {
        for (const element of root.querySelectorAll('*')) {
            for (const attribute of NAMED) {
                const value = element.getAttribute(attribute);
                if (value !== null && value.includes(mark)) {
                    element.setAttribute(attribute, value.split(mark).join(place));
                }
            }
            if (element.hasAttribute('data-mh-repeater')) {
                const name = element.getAttribute('data-mh-repeater');
                if (name !== null && name.includes(mark)) {
                    element.setAttribute('data-mh-repeater', name.split(mark).join(place));
                }
            }
            if (element instanceof HTMLTemplateElement) {
                writePlace(element.content, mark, place);
            }
        }
    };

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
        writePlace(copy, list.getAttribute('data-mh-repeater-mark') || PLACE, String(place));
        const row = copy.querySelector('[data-mh-repeater-row]');
        rows.append(copy);

        return row instanceof HTMLElement ? row : null;
    };

    /**
     * Disable Add where the list holds as many rows as it takes, and show the words that say so; enable it
     * again, and hide them, below that.
     *
     * @param {HTMLElement} list The list.
     */
    const limit = (list) => {
        const most = Number(list.getAttribute('data-mh-repeater-most'));
        const add = list.querySelector(':scope > [data-mh-repeater-add]');
        if (!most || !(add instanceof HTMLButtonElement) || add.hasAttribute('data-mh-repeater-withheld')) {
            return;
        }
        const rows = list.querySelector(':scope > [data-mh-repeater-rows]');
        const full = (rows ? rows.querySelectorAll(':scope > [data-mh-repeater-row]').length : 0) >= most;
        const words = list.querySelector(':scope > [data-mh-repeater-most-words]');
        add.disabled = full;
        if (words instanceof HTMLElement) {
            words.hidden = !full;
            if (full) {
                add.setAttribute('aria-describedby', words.id);
            } else {
                add.removeAttribute('aria-describedby');
            }
        }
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
            limit(list);
            list.dispatchEvent(new CustomEvent('mh:rows-changed', { bubbles: true }));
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
        if (!list.querySelector(':scope > [data-mh-repeater-rows] > [data-mh-repeater-row]')) {
            next = addRow(list);
        }
        limit(list);
        list.dispatchEvent(new CustomEvent('mh:rows-changed', { bubbles: true }));
        const field = next ? next.querySelector(FOCUSABLE) : list.querySelector(':scope > [data-mh-repeater-add]');
        if (field instanceof HTMLElement) {
            field.focus();
        }
    });
})();
