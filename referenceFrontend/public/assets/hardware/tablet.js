// The check-in tablet's own two rules for its name's box (docs/design.md HW-11, EVT-9), on the one page
// that loads this file. The box itself is the kit's combobox (<x-combobox>, public/assets/combobox.js),
// which asks the page for the matches as the person types and shows them in its list; the page works
// without either script, the name's form sent with Enter and the page drawn with the matches.
//
// A search draws no answer, so the first key typed clears the line of the last press (#tabletAnswer).
// The box is emptied 30 seconds after the last key, and the combobox told so (the event input), which
// closes its list: a name typed at a door does not stay. A check-in's redraw draws the box empty by itself
// (the event mh:parts naming its part). Nothing is built from text. It keeps nothing: no name goes into a
// browser store, the page's address or the console, and it talks to no address at all.
'use strict';

(() => {
    if (document.getElementById('tablet-field') === null) {
        return;
    }

    /** How long after the last key the box is emptied, in milliseconds. */
    const IDLE = 30000;

    /** The answer of the last press. */
    const ANSWER = 'tabletAnswer';

    /** The part that holds the name's box, which only a check-in redraws. */
    const SEARCH = 'tabletSearch';

    /** The timer that empties the box; null for none. */
    let idle = null;

    /** Whether this script is emptying the box, so its own event is not taken as a key. */
    let emptying = false;

    /**
     * The name's box, as the page holds it now.
     *
     * @returns {HTMLInputElement|null}
     */
    const field = () => {
        const found = document.getElementById('tablet-field');
        return found instanceof HTMLInputElement ? found : null;
    };

    /** Empty the box, and tell the combobox. */
    const emptyField = () => {
        const typed = field();
        if (typed === null || typed.value === '') {
            return;
        }
        typed.value = '';
        emptying = true;
        typed.dispatchEvent(new Event('input', { bubbles: true }));
        emptying = false;
    };

    document.addEventListener('input', (event) => {
        if (emptying || event.target === null || event.target !== field()) {
            return;
        }
        window.clearTimeout(idle);
        idle = window.setTimeout(emptyField, IDLE);
        document.getElementById(ANSWER)?.replaceChildren();
    });

    document.addEventListener('mh:parts', (event) => {
        const ids = event instanceof CustomEvent && event.detail && Array.isArray(event.detail.ids) ? event.detail.ids : [];
        if (ids.includes(SEARCH)) {
            window.clearTimeout(idle);
        }
    });
})();
