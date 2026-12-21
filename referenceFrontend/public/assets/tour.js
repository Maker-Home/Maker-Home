// A page's guided tour (docs/design.md POR-21; resources/views/components/tour.blade.php, tour/start
// and tour/offer). It knows no page: it reads the tour from the page's hidden list, marked
// data-mh-tour with the tour's name and version, each item a step with its title, its text and, where
// it has one, the name of the control it lights. A control says it is that one with
// data-mh-tour-target, which may name more than one step, apart by spaces. A step whose target is not on the page is left out, and so is one whose target
// is in the page and not displayed (folded away, or inside a closed menu); one with no target stands
// in the middle of the page. The committed library, vendor/driver.js, dims the page, lights the control
// and holds the keys and the focus; each popover is filled with textContent alone, and reads Back, Next
// or Done and "2 of 7". During a tour only the tour's own buttons act: the lit control cannot be
// pressed, and a press on the dimmed page does nothing. The library marks the lit control as opening the
// popover, aria-expanded among the marks; a control whose role does not take aria-expanded, a field's
// wrapper or a group, loses that one mark again, so the page stays within what ARIA allows.
//
// That the tour was taken is kept with the person, in the frontend's app data for them (API-27): the page
// writes the version they took in data-mh-tour-taken, or "unknown" where it could not be read, and the
// browser keeps its own note beside it, by the tour's name and version. A tour counts as taken at the
// higher of the two. As it starts, and as Not now is pressed, the note is kept and the tour's name and
// version are sent to the frontend's own address (TAKEN_ADDRESS), which keeps them with the person; a send
// that fails leaves the note to stand in its place. Where the note is higher than what the page says the
// person took, it is sent up once, so a tour taken before in this browser is not offered elsewhere. A
// tour marked auto starts by itself while it is not taken; a raised version is not taken. Take the tour
// (data-mh-tour-start) is shown where the page has a tour with a step to show, and starts it. An offer
// of a tour on another page (data-mh-tour-offer) is shown while that tour is not taken, and its Not now
// keeps it as taken; a link to that tour (data-mh-tour-again) is shown in its place once it is taken.
// A page whose controls must first be set for its tour names the address that sets them
// (data-mh-tour-prepare): starting the tour opens that address in its place, and the page it comes back
// to says so (data-mh-tour-now) and starts the tour at once, whether or not it was taken. The store is
// read and written inside a try, so a browser that refuses it still runs the tour and offers it again
// where the page does not say it was taken; a tour that starts by itself is then not set for, so the page is not set again at each opening.
// A step's target is found as the tour starts, so a control in a part the page redrew in place
// (public/assets/parts.js) is found as it stands then, and a Take the tour drawn in such a part is shown
// and started like one drawn with the page (the event mh:parts).
// It loads nothing and talks to no address but the frontend's own.
'use strict';

(() => {
    /** What the kept line's name begins with; the tour's name follows. */
    const KEPT = 'mhTour.';

    /** The controls whose role takes aria-expanded, which the library sets on the control it lights. */
    const TAKES_EXPANDED = 'button, a[href], summary, select, [role="button"], [role="combobox"], [role="link"], [role="tab"], [role="menuitem"]';

    /** The frontend's address that keeps a tour as taken with the person. */
    const TAKEN_ADDRESS = '/tours/taken';

    /** The tours sent up in this page already, by name, so each is sent once. */
    const sent = new Set();

    /** The words of the popover's buttons and of where it stands. */
    const WORDS = { back: 'Back', next: 'Next', done: 'Done', close: 'Close', progress: '{{current}} of {{total}}' };

    /** What the library is given for a title and a text, so it shows both; the words are put in with textContent. */
    const FILLED = ' ';

    /**
     * The version of the tour of that name this browser's note keeps, or 0 where it keeps none.
     *
     * @param {string} name
     * @returns {number}
     */
    const noted = (name) => {
        try {
            const kept = Number.parseInt(window.localStorage.getItem(KEPT + name) || '', 10);
            return Number.isInteger(kept) && kept > 0 ? kept : 0;
        } catch {
            return 0;
        }
    };

    /**
     * The version of its tour the page says the person took, from an element's data-mh-tour-taken: 0
     * for none, and null where the page could not read it.
     *
     * @param {HTMLElement} element
     * @returns {?number}
     */
    const takenOnPage = (element) => {
        const version = Number.parseInt(element.dataset.mhTourTaken || '', 10);
        return Number.isInteger(version) && version >= 0 ? version : null;
    };

    /**
     * Whether the tour of that name has been taken at that version or a later one, by the higher of
     * what the page says and the browser's note.
     *
     * @param {string} name
     * @param {number} version
     * @param {HTMLElement} element The tour's element on the page, which carries data-mh-tour-taken.
     * @returns {boolean}
     */
    const taken = (name, version, element) => Math.max(noted(name), takenOnPage(element) ?? 0) >= version;

    /**
     * Send the tour of that name, taken at that version, to be kept with the person. Nothing waits on
     * the answer: a send that fails leaves the browser's note.
     *
     * @param {string} name
     * @param {number} version
     * @returns {void}
     */
    const send = (name, version) => {
        sent.add(name);
        try {
            window.fetch(TAKEN_ADDRESS, {
                method: 'POST',
                credentials: 'same-origin',
                redirect: 'manual',
                cache: 'no-store',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ name, version }),
            }).catch(() => {});
        } catch {
            // The note stands in its place.
        }
    };

    /**
     * Keep the tour of that name as taken at that version: in the browser's note, and with the person.
     *
     * @param {string} name
     * @param {number} version
     * @returns {boolean} Whether the browser kept its note.
     */
    const keepTaken = (name, version) => {
        send(name, version);
        try {
            window.localStorage.setItem(KEPT + name, String(version));
            return true;
        } catch {
            // A browser that refuses the store offers the tour again where the person's own record does not say it was taken.
            return false;
        }
    };

    /**
     * Send the browser's note up once, where it is higher than what the page says the person took.
     *
     * @param {string} name
     * @param {HTMLElement} element The tour's element on the page, which carries data-mh-tour-taken.
     * @returns {void}
     */
    const sendNoteUp = (name, element) => {
        const onPage = takenOnPage(element);
        const note = noted(name);
        if (onPage !== null && note > onPage && !sent.has(name)) {
            send(name, note);
        }
    };

    /**
     * A declared version, read from an element's data-mh-tour-version, or null where it is not one.
     *
     * @param {HTMLElement} element
     * @returns {?number}
     */
    const versionOf = (element) => {
        const version = Number.parseInt(element.dataset.mhTourVersion || '', 10);
        return Number.isInteger(version) && version >= 1 ? version : null;
    };

    /**
     * Show each link to the tour of that name, kept for once its offer has ended.
     *
     * @param {string} name
     * @returns {void}
     */
    const showAgain = (name) => {
        for (const link of document.querySelectorAll('[data-mh-tour-again]')) {
            if (link instanceof HTMLElement && link.dataset.mhTourAgain === name) {
                link.hidden = false;
            }
        }
    };

    for (const link of document.querySelectorAll('[data-mh-tour-again]')) {
        const name = link.dataset.mhTourAgain || '';
        const version = versionOf(link);
        if (name === '' || version === null) {
            continue;
        }
        sendNoteUp(name, link);
        if (taken(name, version, link)) {
            link.hidden = false;
        }
    }

    for (const offer of document.querySelectorAll('[data-mh-tour-offer]')) {
        const name = offer.dataset.mhTourOffer || '';
        const version = versionOf(offer);
        if (name === '' || version === null) {
            continue;
        }
        sendNoteUp(name, offer);
        if (taken(name, version, offer)) {
            continue;
        }
        offer.hidden = false;
        offer.querySelector('[data-mh-tour-dismiss]')?.addEventListener('click', () => {
            keepTaken(name, version);
            offer.hidden = true;
            showAgain(name);
        });
    }

    /**
     * Find the page's tour, show Take the tour, and start the tour where it starts by itself. It runs
     * once every deferred script has run, so the library is there whichever part loaded this first.
     *
     * @returns {void}
     */
    const run = () => {
        const list = document.querySelector('ol[data-mh-tour]');
        const library = window.driver?.js?.driver;
        if (!(list instanceof HTMLElement) || typeof library !== 'function') {
            return;
        }
        const name = list.dataset.mhTour || '';
        const version = versionOf(list);
        if (name === '' || version === null) {
            return;
        }
        sendNoteUp(name, list);
        const prepare = list.dataset.mhTourPrepare || '';
        const now = list.hasAttribute('data-mh-tour-now');

        /**
         * The steps to show, as the page stands now: a step whose target is not on the page, or is in it
         * and not displayed (it has no box), is left out.
         *
         * @returns {{element: (Element|undefined), title: string, text: string}[]}
         */
        const steps = () => {
            const shown = [];
            for (const item of list.querySelectorAll('li[data-mh-tour-step]')) {
                const target = item.getAttribute('data-mh-tour-for');
                const element = target === null ? undefined : document.querySelector('[data-mh-tour-target~="' + CSS.escape(target) + '"]');
                if (element === null || (element !== undefined && element.getClientRects().length === 0)) {
                    continue;
                }
                shown.push({
                    element,
                    title: item.querySelector('[data-mh-tour-title]')?.textContent?.trim() || '',
                    text: item.querySelector('[data-mh-tour-text]')?.textContent?.trim() || '',
                });
            }
            return shown;
        };

        /**
         * Start the tour from its first step, and keep it as taken; on a page that must first be set for
         * it and is not yet, open the address that sets it in its place.
         *
         * @returns {void}
         */
        const start = () => {
            if (prepare !== '' && !now) {
                window.location.assign(prepare);
                return;
            }
            const shown = steps();
            if (shown.length === 0) {
                return;
            }
            keepTaken(name, version);
            const tour = library({
                steps: shown.map((step) => ({
                    element: step.element,
                    popover: {
                        title: FILLED,
                        description: FILLED,
                        onPopoverRender: (popover) => {
                            popover.title.textContent = step.title;
                            popover.description.textContent = step.text;
                        },
                    },
                })),
                animate: !window.matchMedia('(prefers-reduced-motion: reduce)').matches,
                showProgress: true,
                showButtons: ['previous', 'next', 'close'],
                progressText: WORDS.progress,
                prevBtnText: WORDS.back,
                nextBtnText: WORDS.next,
                doneBtnText: WORDS.done,
                closeBtnLabel: WORDS.close,
                popoverClass: 'mh-tour-popover',
                disableActiveInteraction: true,
                overlayClickBehavior: 'none',
                allowKeyboardControl: true,
                onHighlighted: (element) => {
                    if (element instanceof HTMLElement && !element.matches(TAKES_EXPANDED)) {
                        element.removeAttribute('aria-expanded');
                    }
                },
            });
            tour.drive();
        };

        const wired = new WeakSet();

        /**
         * Show each Take the tour not shown yet and have it start the tour, where the tour has a step
         * to show.
         *
         * @returns {void}
         */
        const wire = () => {
            const any = steps().length > 0;
            for (const button of document.querySelectorAll('[data-mh-tour-start]')) {
                if (!(button instanceof HTMLButtonElement) || !any || wired.has(button)) {
                    continue;
                }
                wired.add(button);
                button.hidden = false;
                button.addEventListener('click', start);
            }
        };

        wire();
        document.addEventListener('mh:parts', wire);

        if (now) {
            start();
        } else if (list.hasAttribute('data-mh-tour-auto') && !taken(name, version, list) && (prepare === '' || keepTaken(name, version))) {
            start();
        }
    };

    document.addEventListener('DOMContentLoaded', run, { once: true });
})();
