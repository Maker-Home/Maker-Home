// Every form that is sent with POST is sent once (docs/design.md R128, API-4): the session lock only
// queues a second press, and the second request would still run, so a double press on a form that makes
// a record would make two. The page shell loads this file on every page, and no form carries a mark of
// its own. As a form is sent, a further press or Enter sends nothing more, and its submit buttons are
// switched off once the browser has taken what the form sends, so the pressed button's own name and
// value still go with it. A form another script holds back until it is ready (the passkey script,
// which sends the form itself once the browser has answered) is left as it is until it is sent. A page
// the browser brings back from its history has its forms ready to send again. It loads nothing, stores
// nothing and talks to no address.
'use strict';

(() => {
    const sent = new WeakSet();

    const submitButtons = (form) => Array.from(form.elements).filter((element) =>
        (element instanceof HTMLButtonElement || element instanceof HTMLInputElement) && element.type === 'submit');

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method !== 'post' || event.defaultPrevented) {
            return;
        }
        if (sent.has(form)) {
            event.preventDefault();
            return;
        }
        sent.add(form);
        window.setTimeout(() => {
            for (const button of submitButtons(form)) {
                button.disabled = true;
            }
        }, 0);
    });

    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) {
            return;
        }
        for (const form of document.querySelectorAll('form')) {
            if (sent.has(form)) {
                sent.delete(form);
                for (const button of submitButtons(form)) {
                    button.disabled = false;
                }
            }
        }
    });
})();
