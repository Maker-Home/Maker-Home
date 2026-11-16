// The panel that waits for a charge checks it again by itself (docs/design.md PAY-16): where the server
// has not settled the charge of a press yet, the event's page draws a sentence that says so and a link,
// Check again, to the page itself, in an element marked data-mh-check-again with the seconds to wait
// and data-mh-check-again-for with the charge. This file, which that page alone loads, follows the link
// after those seconds, so the page reads the charge again and says what came of it; with script off a
// person presses the link. A read never charges again. It follows the link a limited number of times
// for one charge, counted in the tab's session storage under the charge, and then leaves the link to be
// pressed by hand. Where the panel is shown in the modal over the calendar, this file is not run, and
// public/assets/modal.js reads the link again in the modal in the same way. It loads nothing, keeps
// nothing secret and talks to no address but the page's own.
'use strict';

(() => {
    /** How many times one charge is checked again by itself. */
    const MOST = 20;

    /** The start of the key the count is kept under, with the charge after it. */
    const KEY = 'mhCheckAgain:';

    const marked = document.querySelector('[data-mh-check-again]');
    if (!(marked instanceof HTMLElement)) {
        return;
    }
    const link = marked.querySelector('a[href]');
    const seconds = Number(marked.getAttribute('data-mh-check-again'));
    const key = KEY + (marked.getAttribute('data-mh-check-again-for') || '');
    if (!(link instanceof HTMLAnchorElement) || !(seconds > 0)) {
        return;
    }
    let count = MOST;
    try {
        count = Number(window.sessionStorage.getItem(key) || '0');
        window.sessionStorage.setItem(key, String(count + 1));
    } catch (refused) {
        // Storage refused: nothing counts the checks, so the link is left to be pressed by hand.
        return;
    }
    if (!(count < MOST)) {
        return;
    }
    window.setTimeout(() => window.location.assign(link.href), seconds * 1000);
})();
