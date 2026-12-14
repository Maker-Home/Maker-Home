// The seats of a course's or a general event's pricing levels, kept one way or the other (docs/design.md
// EVT-43, admin/shared/pricingLevels.blade.php). The levels' table gives each row a switch No limit with the
// level's number beside it, and under the rows a row marked data-mh-seats-total holds the same switch and
// number for the record's own seats. Seats are limited by the record's number or by the levels', never
// both, so: setting a number on a level (its switch turned off) sets the total to No limit, and the total
// row then reads as words, the levels' numbers joined ("6 and no limit"), until no level has a number;
// setting a total (its switch turned off) sets every level to No limit. The total row is shown only while
// the table holds two rows or more: as a second row is added, the one row's number, which was the record's,
// moves to the total, and as the last but one is removed, the total moves to the row left. A switch it
// turns is sent the event change, so public/assets/formFits.js shows or hides its number. The page that
// draws the levels loads this file, a course's page and an event's. With script off every cell stands as drawn and is sent. It keeps
// nothing and talks to no address.
'use strict';

(() => {
    /**
     * The rows of levels of the list a total row stands in.
     *
     * @param {HTMLElement} total The total row.
     * @returns {HTMLElement[]}
     */
    const levelsOf = (total) => {
        const table = total.closest('[data-mh-repeater-rows]');

        return table ? Array.from(table.querySelectorAll(':scope > [data-mh-repeater-row]')) : [];
    };

    /**
     * Turn a switch to a state, and tell the form where it changed.
     *
     * @param {HTMLInputElement|null} control The switch.
     * @param {boolean} on Whether it is to be on.
     */
    const turn = (control, on) => {
        if (control && control.checked !== on) {
            control.checked = on;
            control.dispatchEvent(new Event('change', { bubbles: true }));
        }
    };

    /**
     * A row's switch and its number.
     *
     * @param {Element} row The row of a level, or the total row.
     * @returns {{control: HTMLInputElement|null, number: HTMLInputElement|null}}
     */
    const cellOf = (row) => {
        const control = row.querySelector('input[data-mh-seats-switch]');
        const number = row.querySelector('input[type="number"]');

        return { control: control instanceof HTMLInputElement ? control : null, number: number instanceof HTMLInputElement ? number : null };
    };

    /**
     * Draw the total row as the levels stand: hidden with one row or none, words while a level has a
     * number, and its own switch and number otherwise.
     *
     * @param {HTMLElement} total The total row.
     */
    const draw = (total) => {
        const levels = levelsOf(total);
        total.hidden = levels.length < 2;
        const limited = levels.some((row) => cellOf(row).control?.checked === false);
        const fields = total.querySelector('[data-mh-seats-total-fields]');
        const words = total.querySelector('[data-mh-seats-total-words]');
        if (fields instanceof HTMLElement) {
            fields.hidden = limited;
        }
        if (words instanceof HTMLElement) {
            words.hidden = !limited;
            const each = levels.map((row) => {
                const { control, number } = cellOf(row);
                const typed = number ? number.value.trim() : '';

                return control?.checked === false && typed !== '' ? typed : 'no limit';
            });
            const last = each.pop() ?? '';
            const joined = each.length === 0 ? last : each.join(', ') + ' and ' + last;
            words.textContent = joined.charAt(0).toUpperCase() + joined.slice(1);
        }
        total.setAttribute('data-mh-seats-rows', String(levels.length));
    };

    /**
     * Move the seats between the one row and the total as the rows go from one to two or back.
     *
     * @param {HTMLElement} total The total row.
     */
    const carry = (total) => {
        const levels = levelsOf(total);
        const was = Number(total.getAttribute('data-mh-seats-rows'));
        const own = cellOf(total);
        if (was === 1 && levels.length >= 2) {
            const first = cellOf(levels[0]);
            if (first.control?.checked === false && first.number && first.number.value.trim() !== '' && own.number) {
                own.number.value = first.number.value;
                first.number.value = '';
                turn(first.control, true);
                turn(own.control, false);
            }
        } else if (was >= 2 && levels.length === 1) {
            const only = cellOf(levels[0]);
            if (own.control?.checked === false && own.number && own.number.value.trim() !== '' && only.number) {
                only.number.value = own.number.value;
                own.number.value = '';
                turn(own.control, true);
                turn(only.control, false);
            }
        }
    };

    /**
     * Draw every total row under a root.
     *
     * @param {ParentNode} root Where to look.
     */
    const drawAll = (root) => {
        for (const total of root.querySelectorAll('[data-mh-seats-total]')) {
            if (total instanceof HTMLElement) {
                draw(total);
            }
        }
    };

    document.addEventListener('change', (event) => {
        const control = event.target;
        if (!(control instanceof HTMLInputElement) || !control.hasAttribute('data-mh-seats-switch')) {
            return;
        }
        const table = control.closest('[data-mh-repeater-rows]');
        const total = table ? table.querySelector('[data-mh-seats-total]') : null;
        if (!(total instanceof HTMLElement)) {
            return;
        }
        if (!control.checked && levelsOf(total).length >= 2) {
            if (total.contains(control)) {
                for (const row of levelsOf(total)) {
                    turn(cellOf(row).control, true);
                }
            } else {
                turn(cellOf(total).control, true);
            }
        }
        draw(total);
    });
    document.addEventListener('input', (event) => {
        const field = event.target;
        const row = field instanceof Element ? field.closest('[data-mh-repeater-row]') : null;
        const total = row ? row.parentElement?.querySelector(':scope > tfoot [data-mh-seats-total]') : null;
        if (total instanceof HTMLElement) {
            draw(total);
        }
    });
    document.addEventListener('mh:rows-changed', (event) => {
        const list = event.target instanceof Element ? event.target : null;
        for (const total of list ? list.querySelectorAll('[data-mh-seats-total]') : []) {
            if (total instanceof HTMLElement) {
                carry(total);
                draw(total);
            }
        }
    });
    document.addEventListener('mh:parts', () => drawAll(document));
    drawAll(document);
})();
