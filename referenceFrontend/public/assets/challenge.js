// The check a public paying page draws while public checkout asks one (docs/design.md SEC-12, SEC-15). The
// component <x-feature::signIn.challenge> declares its widget to the kit's widget mechanism (public/assets/widgets.js),
// on an element marked data-mh-challenge with the challenge's id, and this file reads what the widget
// answers, on a page of its own and in the dialog alike. With a token, it writes the challenge's id, a
// full stop and the token into each form's hidden field for it, marked data-mh-challenge-answer, and lets
// each Pay, marked data-mh-challenge-pay and drawn disabled, be pressed: a page with several paying forms
// draws one check for them all. A token that runs out empties the field, and the widget gives a fresh
// one; a form sent without one is asked the check again. Where the widget could not be drawn, the check
// says so. It keeps nothing, and talks to no address.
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
     * Write an answer into every form's field for it.
     *
     * @param {string} answer The answer, or nothing.
     */
    const write = (answer) => {
        for (const field of document.querySelectorAll('input[data-mh-challenge-answer]')) {
            if (field instanceof HTMLInputElement) {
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
        write((check.getAttribute('data-mh-challenge') || '') + '.' + token);
        for (const pay of document.querySelectorAll('button[data-mh-challenge-pay]')) {
            if (pay instanceof HTMLButtonElement) {
                pay.disabled = false;
            }
        }
    });

    document.addEventListener('mh:widget-expired', (event) => {
        if (checkOf(event) !== null) {
            write('');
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
