// A page that shows what changes by itself reads itself again while it is open (docs/design.md INT-14):
// the Hardware page marks the part that changes with data-mh-read-again, its seconds, and an id. This
// file, which that page alone loads, fetches the page's own address from the frontend every so many
// seconds, reads the answer as a document, and moves the nodes of the element of the same id into the
// marked one, in place of what it held. It waits while a dialog is open, while a box asking "are you
// sure" is open, while the tab is hidden and while a read is under way, and it stops at an answer that
// is not the page. Nothing is built from text, no script in the answer runs, it keeps nothing and talks
// to no address but the page's own. With script off a person reads the page again by hand.
'use strict';

(() => {
    const marked = document.querySelector('[data-mh-read-again][id]');
    if (!(marked instanceof HTMLElement) || typeof fetch !== 'function' || typeof DOMParser !== 'function') {
        return;
    }
    const seconds = Number(marked.getAttribute('data-mh-read-again'));
    if (!(seconds > 0)) {
        return;
    }
    let reading = false;
    let stopped = false;

    /** Whether a person is in the middle of something the page must not be swapped under. */
    const busy = () => document.hidden || document.querySelector('dialog[open]') !== null || marked.querySelector('details[open]') !== null;

    const readAgain = async () => {
        if (reading || stopped || busy()) {
            return;
        }
        reading = true;
        try {
            const answer = await fetch(window.location.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin' });
            const type = answer.headers.get('Content-Type') || '';
            if (!answer.ok || !type.startsWith('text/html')) {
                stopped = true;
                return;
            }
            const page = new DOMParser().parseFromString(await answer.text(), 'text/html');
            const fresh = page.getElementById(marked.id);
            if (!(fresh instanceof HTMLElement) || busy()) {
                return;
            }
            marked.replaceChildren(...Array.from(fresh.childNodes).map((node) => document.adoptNode(node)));
        } catch (failed) {
            // The frontend could not be reached this time: the next read tries again.
        } finally {
            reading = false;
        }
    };

    window.setInterval(readAgain, seconds * 1000);
})();
