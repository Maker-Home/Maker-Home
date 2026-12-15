// The check a public page draws while a challenge plugin is on (docs/design.md SEC-12, SEC-15): a paying
// page's and a sign-in page's. The component <x-feature::signIn.challenge> declares its widget to the kit's
// widget mechanism (public/assets/widgets.js), on an element marked data-mh-challenge with the challenge's
// id, and this file reads what the widget answers, on a page of its own and in the dialog alike. With a
// token, it writes the challenge's id, a full stop and the token into each hidden field marked
// data-mh-challenge-answer with that id, and lets each button marked data-mh-challenge-send with that id,
// drawn disabled, be pressed: a page with several paying forms draws one check for them all, and a page
// with two checks, a session's checkout and its panel's sign-in, answers each form with its own. A token
// that runs out empties the fields, and the widget gives a fresh one; a form sent without one is asked the
// check again. Where the widget could not be drawn, the check says so. It keeps nothing, and talks to no
// address.
'use strict';

(() => {
    if (window.mhChallenge === true) {
        return;
    }
    window.mhChallenge = true;

    /**
     * The check an event came from, where it came from one.
     *
     * @param {Event} event The widget's event.
     * @returns {HTMLElement|null}
     */
    const checkOf = (event) => (event.target instanceof HTMLElement && event.target.hasAttribute('data-mh-challenge') ? event.target : null);

    /**
     * Write an answer into every field for one check.
     *
     * @param {string} id The check's challenge id.
     * @param {string} answer The answer, or nothing.
     */
    const write = (id, answer) => {
        for (const field of document.querySelectorAll('input[data-mh-challenge-answer]')) {
            if (field instanceof HTMLInputElement && field.getAttribute('data-mh-challenge-answer') === id) {
                field.value = answer;
            }
        }
    };

    document.addEventListener('mh:widget-answer', (event) => {
        const check = checkOf(event);
        const token = event instanceof CustomEvent ? event.detail : null;
        if (check === null || typeof token !== 'string' || token === '') {
            return;
        }
        const id = check.getAttribute('data-mh-challenge') || '';
        write(id, id + '.' + token);
        for (const button of document.querySelectorAll('button[data-mh-challenge-send]')) {
            if (button instanceof HTMLButtonElement && button.getAttribute('data-mh-challenge-send') === id) {
                button.disabled = false;
            }
        }
    });

    document.addEventListener('mh:widget-expired', (event) => {
        const check = checkOf(event);
        if (check !== null) {
            write(check.getAttribute('data-mh-challenge') || '', '');
        }
    });

    document.addEventListener('mh:widget-error', (event) => {
        const check = checkOf(event);
        const problem = check !== null && check.parentElement ? check.parentElement.querySelector('[data-mh-challenge-problem]') : null;
        if (problem instanceof HTMLElement) {
            problem.classList.remove('d-none');
        }
    });
})();
