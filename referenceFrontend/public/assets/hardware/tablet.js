// Finding a name as it is typed, on a check-in tablet's screen at the door (docs/design.md HW-11, EVT-9),
// the one page that loads this file. The page works without it: the name's form is sent with Enter and
// the page is drawn with the matches.
//
// As the person types in the name's field (form[data-mh-tablet-search]), after a pause, it asks
// assets/parts.js, the one script that draws a part, to redraw the matches and the answer of the last
// press from the page the form sends to (the event mh:read with ids), in the body of a POST with the
// form's own fields, so the name is in no address. The page draws no answer for a search, so the line of
// the last press is cleared by the first key, and it draws no matches under three letters. Enter asks at
// once. parts.js drops the answer to an older ask, and the matches' own life (data-mh-good-for) empties
// them 30 seconds after they were last drawn.
//
// What parts.js cannot do is empty a field's value: this script empties the name's field 30 seconds
// after the last key, and a check-in's redraw empties it by itself (the event mh:parts, whose answer
// draws it empty). Nothing is built from text and nothing in the answer runs. It keeps nothing: no name
// goes into a browser store, the page's address or the console, and it talks to no address but the
// frontend's own.
'use strict';

(() => {
    if (!document.documentElement.hasAttribute('data-mh-parts') || document.querySelector('form[data-mh-tablet-search]') === null) {
        return;
    }

    /** How long typing pauses before the parts are asked for, in milliseconds. */
    const PAUSE = 300;

    /** How long after the last key the field is emptied, in milliseconds. */
    const IDLE = 30000;

    /** The parts a search redraws: the answer of the last press, and the matches. */
    const REDRAWN = ['tabletAnswer', 'tabletMatches'];

    /** The part that holds the name's field, which only a check-in redraws. */
    const SEARCH = 'tabletSearch';

    /** The timer of the pause; null for none. */
    let pausing = null;

    /** The timer that empties the field; null for none. */
    let idle = null;

    /**
     * The name's form, as the page holds it now.
     *
     * @returns {HTMLFormElement|null}
     */
    const form = () => {
        const found = document.querySelector('form[data-mh-tablet-search]');
        return found instanceof HTMLFormElement ? found : null;
    };

    /**
     * The name's field, as the page holds it now.
     *
     * @returns {HTMLInputElement|null}
     */
    const field = () => {
        const found = form()?.elements.namedItem('name');
        return found instanceof HTMLInputElement ? found : null;
    };

    /** Empty the field. */
    const emptyField = () => {
        window.clearTimeout(pausing);
        const typed = field();
        if (typed !== null) {
            typed.value = '';
        }
    };

    /** Ask parts.js to redraw the answer and the matches for what is typed. */
    const search = () => {
        const sending = form();
        if (sending === null) {
            return;
        }
        const body = new URLSearchParams(new FormData(sending));
        document.dispatchEvent(new CustomEvent('mh:read', { detail: { address: sending.action, method: 'POST', body, ids: REDRAWN, answer: () => {}, taken: false } }));
    };

    document.addEventListener('input', (event) => {
        if (event.target === null || event.target !== field()) {
            return;
        }
        window.clearTimeout(pausing);
        window.clearTimeout(idle);
        idle = window.setTimeout(emptyField, IDLE);
        pausing = window.setTimeout(search, PAUSE);
    });

    // Taken before the scripts that send a form, so Enter asks here and sends nothing.
    document.addEventListener('submit', (event) => {
        if (event.target === null || event.target !== form()) {
            return;
        }
        event.preventDefault();
        window.clearTimeout(pausing);
        search();
    }, true);

    document.addEventListener('mh:parts', (event) => {
        const ids = event instanceof CustomEvent && event.detail && Array.isArray(event.detail.ids) ? event.detail.ids : [];
        if (ids.includes(SEARCH)) {
            window.clearTimeout(pausing);
            window.clearTimeout(idle);
        }
    });
})();
