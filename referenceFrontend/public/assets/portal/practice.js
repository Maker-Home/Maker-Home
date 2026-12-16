// The practice class's row on the Teaching list, and its card drawn as submitted (docs/design.md POR-21,
// EVT-48). The pages work without this file: the row is then the first of the list.
//
// That a person has done the practice class is kept with the person, in the frontend's app data for them
// (API-27), and the browser keeps its own note beside it, one line, KEPT. Where the practice class's card
// is drawn with its attendance submitted (data-mh-practice-done), this writes the note and sends that it was
// done to the frontend's own address (DONE_ADDRESS), which keeps it with the person; a send that fails leaves
// the note to stand in its place. Where the row (data-mh-practice) carries data-mh-practice-taken, the list
// says what the person's record holds: "true", "false", or "unknown" where it could not be read. Where the
// note is kept and the list says the record holds none, the note is sent up once. Where either says done,
// the row moves to the foot of its list and is dimmed, and is still a link. The store is read and written
// inside a try, so a browser that refuses it goes by the page alone.
// It loads nothing and talks to no address but the frontend's own.
'use strict';

(() => {
    /** The line the browser keeps once the practice class was done. */
    const KEPT = 'mhPracticeClass';

    /** The frontend's address that keeps the practice class as done with the person. */
    const DONE_ADDRESS = '/tours/practice-done';


    /**
     * Send that the practice class was done, to be kept with the person. Nothing waits on the answer.
     *
     * @returns {void}
     */
    const send = () => {
        try {
            window.fetch(DONE_ADDRESS, { method: 'POST', credentials: 'same-origin', redirect: 'manual', cache: 'no-store' }).catch(() => {});
        } catch {
            // The note stands in its place.
        }
    };

    /**
     * Whether the browser keeps that the practice class was done.
     *
     * @returns {boolean}
     */
    const noted = () => {
        try {
            return window.localStorage.getItem(KEPT) !== null;
        } catch {
            return false;
        }
    };

    if (document.querySelector('[data-mh-practice-done]') !== null) {
        if (!noted()) {
            try {
                window.localStorage.setItem(KEPT, '1');
            } catch {
                // A browser that refuses the store goes by the page alone.
            }
            send();
        }

        return;
    }

    const row = document.querySelector('[data-mh-practice]');
    if (!(row instanceof HTMLElement) || !(row.parentElement instanceof HTMLElement)) {
        return;
    }
    const onPage = row.dataset.mhPracticeTaken || 'unknown';

    if (onPage === 'false' && noted()) {
        send();
    }

    if (onPage === 'true' || noted()) {
        row.parentElement.append(row);
        row.classList.add('opacity-50');
    }
})();
