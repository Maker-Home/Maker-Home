// Rows of a list ticked and put in order, such as the documents a program or a certification carries
// (docs/design.md CNT-7; resources/views/admin/documents/carriedFields.blade.php, the group Documents of
// their Edit). A list marked data-mh-order holds rows marked data-mh-order-row, each with its tick
// (data-mh-order-tick), its field of position (inside data-mh-order-position) and its title
// (data-mh-order-title). The server draws the ticked rows first, each with its place among them, and sends
// the ticked ones ordered by their positions. This script hides the fields of position and draws on each
// ticked row two buttons, Move up and Move down, each with the row's title in its accessible name, which
// move the row among the ticked ones and set every position to match; the first's Move up and the last's
// Move down are drawn disabled, each saying why. Ticking a row puts it last among the ticked ones, and
// unticking it clears its position and puts it first among the unticked ones. Nothing is sent until the
// form is. It is only an enhancement: with script off every field shows and the positions typed set the
// order. It works on a list drawn in the page, on one a modal shows (each time the dialog shows nodes,
// mh:modal-shown) and on one a part redrawn in place brings (mh:parts), loaded by the Edit's own page,
// by each page that opens it in a modal, a certification's, and by a program's page, which is its form.
//
// A list of rows with no tick, as the kit's list of like rows draws one with `ordered` (<x-repeater>, a
// class's links), holds every row in its order: Move up and Move down show on each only where there are two
// or more, a row the list adds (mh:rows-changed) gains them and goes last, and a row's title for the
// buttons' names is the value of its field marked data-mh-order-title-field, as it was when they were
// drawn. It stores nothing and talks to no address.
'use strict';

(() => {
    if (window.mhOrderRows === true) {
        return;
    }
    window.mhOrderRows = true;

    /**
     * The rows of a list.
     *
     * @param {Element} list The list.
     * @returns {HTMLElement[]}
     */
    const rowsOf = (list) => Array.from(list.querySelectorAll('[data-mh-order-row]'));

    /**
     * A row's tick.
     *
     * @param {Element} row The row.
     * @returns {HTMLInputElement|null}
     */
    const tickOf = (row) => row.querySelector('input[data-mh-order-tick]');

    /**
     * Whether a row is ticked.
     *
     * @param {Element} row The row.
     * @returns {boolean}
     */
    const ticked = (row) => {
        const tick = tickOf(row);
        return tick === null ? true : tick.checked;
    };

    /**
     * Whether a list's rows are all in its order, having no tick.
     *
     * @param {Element} list The list.
     * @returns {boolean}
     */
    const untickable = (list) => rowsOf(list).every((row) => tickOf(row) === null);

    /**
     * One of a row's two buttons.
     *
     * @param {Element} row The row.
     * @param {'up'|'down'} way Which.
     * @returns {HTMLButtonElement|null}
     */
    const buttonOf = (row, way) => row.querySelector(`button[data-mh-order-move="${way}"]`);

    /**
     * Set every row's position and its buttons by where it now stands: the ticked ones 1, 2, …, the rest
     * none.
     *
     * @param {Element} list The list.
     */
    const number = (list) => {
        const chosen = rowsOf(list).filter(ticked);
        const single = untickable(list) && chosen.length < 2;
        for (const row of rowsOf(list)) {
            const at = chosen.indexOf(row);
            const field = row.querySelector('[data-mh-order-position] input');
            const value = at < 0 ? '' : String(at + 1);
            if (field instanceof HTMLInputElement && field.value !== value) {
                field.value = value;
                field.dispatchEvent(new Event('input', { bubbles: true }));
            }
            const moves = row.querySelector('[data-mh-order-moves]');
            if (moves instanceof HTMLElement) {
                moves.hidden = at < 0 || single;
            }
            const up = buttonOf(row, 'up');
            const down = buttonOf(row, 'down');
            if (up) {
                up.disabled = at <= 0;
                up.title = at === 0 ? 'Already first' : '';
            }
            if (down) {
                down.disabled = at < 0 || at === chosen.length - 1;
                down.title = at >= 0 && at === chosen.length - 1 ? 'Already last' : '';
            }
        }
    };

    /**
     * One button of a row.
     *
     * @param {string} words What it says.
     * @param {string} title The row's title, in its accessible name.
     * @param {'up'|'down'} way Which way it moves the row.
     * @returns {HTMLButtonElement}
     */
    const button = (words, title, way) => {
        const made = document.createElement('button');
        made.type = 'button';
        made.className = 'btn btn-sm btn-outline-secondary';
        made.setAttribute('data-mh-order-move', way);
        made.setAttribute('data-testid', way === 'up' ? 'orderMoveUp' : 'orderMoveDown');
        made.append(words);
        const named = document.createElement('span');
        named.className = 'visually-hidden';
        named.textContent = ` ${title}`;
        made.append(named);
        return made;
    };

    /**
     * Draw the buttons on each row of a list that has none yet, hide its fields of position, and number it.
     *
     * @param {Element} list The list.
     */
    const draw = (list) => {
        list.setAttribute('data-mh-order-drawn', '');
        for (const row of rowsOf(list)) {
            if (row.querySelector('[data-mh-order-moves]')) {
                continue;
            }
            const position = row.querySelector('[data-mh-order-position]');
            if (position instanceof HTMLElement) {
                position.hidden = true;
            }
            const field = row.querySelector('[data-mh-order-title-field]');
            const title = row.getAttribute('data-mh-order-title') || (field instanceof HTMLInputElement ? field.value : '');
            const moves = document.createElement('span');
            moves.className = 'mh-order-row__moves';
            moves.setAttribute('data-mh-order-moves', '');
            moves.append(button('Move up', title, 'up'), button('Move down', title, 'down'));
            row.append(moves);
        }
        number(list);
    };

    /**
     * Draw the buttons on every list under a root not drawn yet.
     *
     * @param {ParentNode} root Where to look.
     */
    const apply = (root) => {
        for (const list of root.querySelectorAll('[data-mh-order]')) {
            if (!list.hasAttribute('data-mh-order-drawn')) {
                draw(list);
            }
        }
    };

    document.addEventListener('click', (event) => {
        const pressed = event.target instanceof Element ? event.target.closest('button[data-mh-order-move]') : null;
        const row = pressed?.closest('[data-mh-order-row]');
        const list = row?.closest('[data-mh-order]');
        if (!pressed || !row || !list || pressed.disabled) {
            return;
        }
        event.preventDefault();
        const way = pressed.getAttribute('data-mh-order-move') === 'up' ? 'up' : 'down';
        const chosen = rowsOf(list).filter(ticked);
        const at = chosen.indexOf(row);
        const other = chosen[way === 'up' ? at - 1 : at + 1];
        if (at < 0 || !other) {
            return;
        }
        if (way === 'up') {
            other.before(row);
        } else {
            other.after(row);
        }
        number(list);
        const focus = pressed.disabled ? buttonOf(row, way === 'up' ? 'down' : 'up') : pressed;
        focus?.focus();
    });

    document.addEventListener('change', (event) => {
        const tick = event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mh-order-tick') ? event.target : null;
        const row = tick?.closest('[data-mh-order-row]');
        const list = row?.closest('[data-mh-order]');
        if (!tick || !row || !list || !list.hasAttribute('data-mh-order-drawn')) {
            return;
        }
        const others = rowsOf(list).filter((one) => one !== row && ticked(one));
        const last = others[others.length - 1];
        if (last) {
            last.after(row);
        } else {
            rowsOf(list)[0]?.before(row);
        }
        number(list);
        tick.focus();
    });

    document.addEventListener('mh:rows-changed', (event) => {
        const list = event.target instanceof Element ? event.target.closest('[data-mh-order]') : null;
        if (list) {
            draw(list);
        }
    });

    document.addEventListener('mh:modal-shown', () => apply(document));
    document.addEventListener('mh:parts', () => apply(document));
    apply(document);
})();
