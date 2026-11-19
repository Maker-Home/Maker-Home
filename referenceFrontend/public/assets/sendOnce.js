// Every form that is sent with POST is sent once (docs/design.md R128, API-4): the session lock only
// queues a second press, and the second request would still run, so a double press on a form that makes
// a record would make two. The page shell loads this file on every page, and no form carries a mark of
// its own. As a form is sent, a further press or Enter sends nothing more, and its submit buttons are
// switched off once the browser has taken what the form sends, so the pressed button's own name and
// value still go with it. A form another script holds back until it is ready (the passkey script,
// which sends the form itself once the browser has answered) is left as it is until it is sent. A page
// the browser brings back from its history has its forms ready to send again, and so has a form that
// public/assets/parts.js sent in place and says is free again (the event mh:release on the form), once
// its answer is drawn: only the buttons this file switched off are switched on again. It loads nothing,
// stores nothing and talks to no address.
'use strict';

(() => {
    /** The forms sent, each with the buttons this file switched off. */
    const sent = new WeakMap();

    /**
     * A form's own method, read from its attribute: a field named `method` hides the property.
     *
     * @param {HTMLFormElement} form The form.
     * @returns {string} `post`, `dialog` or `get`.
     */
    const methodOf = (form) => {
        const method = (form.getAttribute('method') || '').toLowerCase();
        return method === 'post' || method === 'dialog' ? method : 'get';
    };

    const submitButtons = (form) => Array.from(form.elements).filter((element) =>
        (element instanceof HTMLButtonElement || element instanceof HTMLInputElement) && element.type === 'submit');

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || methodOf(form) !== 'post' || event.defaultPrevented) {
            return;
        }
        if (sent.has(form)) {
            event.preventDefault();
            return;
        }
        const switched = [];
        sent.set(form, switched);
        window.setTimeout(() => {
            for (const button of submitButtons(form)) {
                if (!button.disabled) {
                    button.disabled = true;
                    switched.push(button);
                }
            }
        }, 0);
    });

    /**
     * Make a sent form ready to send again, switching on the buttons this file switched off.
     *
     * @param {HTMLFormElement} form The form.
     */
    const ready = (form) => {
        const switched = sent.get(form);
        if (switched === undefined) {
            return;
        }
        sent.delete(form);
        for (const button of switched) {
            button.disabled = false;
        }
    };

    document.addEventListener('mh:release', (event) => {
        if (event.target instanceof HTMLFormElement) {
            ready(event.target);
        }
    });

    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) {
            return;
        }
        for (const form of document.querySelectorAll('form')) {
            ready(form);
        }
    });
})();
