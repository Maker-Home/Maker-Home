// The practice class's row on the Teaching list (docs/design.md POR-21). The page works without this
// file: the row is then the first of the list.
//
// That a person has done the practice class is one line kept in the browser, KEPT. Where the list says
// practice attendance was just submitted (data-mh-practice-done), this writes the line. Where the line
// is kept, the row (data-mh-practice) moves to the foot of its list and is dimmed, and is still a link.
// The store is read and written inside a try, so a browser that refuses it leaves the row first.
// It loads nothing and talks to no address.
'use strict';

(() => {
    /** The line the browser keeps once the practice class was done. */
    const KEPT = 'mhPracticeClass';

    const row = document.querySelector('[data-mh-practice]');
    if (!(row instanceof HTMLElement) || !(row.parentElement instanceof HTMLElement)) {
        return;
    }

    if (document.querySelector('[data-mh-practice-done]') !== null) {
        try {
            window.localStorage.setItem(KEPT, '1');
        } catch {
            // A browser that refuses the store keeps the row first.
        }
    }

    /**
     * Whether the browser keeps that the practice class was done.
     *
     * @returns {boolean}
     */
    const done = () => {
        try {
            return window.localStorage.getItem(KEPT) !== null;
        } catch {
            return false;
        }
    };

    if (done()) {
        row.parentElement.append(row);
        row.classList.add('opacity-50');
    }
})();
