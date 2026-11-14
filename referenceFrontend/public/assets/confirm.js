// The script of the dialog that confirms it is you (docs/design.md SEC-18, SEC-59, D200). The server
// draws the dialog open, as a box at the top of the page, with an ordinary form for each way, so that
// it works without this file. Here it is opened as a modal over the page, Escape follows its Cancel
// link, which drops what waited, and a form's buttons are switched off once it is sent, so a second
// press sends nothing. A form the passkey script holds back until the browser has answered is left as
// it is. It loads nothing, stores nothing and talks to no address.
'use strict';

(() => {
    const dialog = document.querySelector('dialog[data-mh-confirm]');
    if (!dialog) {
        return;
    }
    const cancel = dialog.querySelector('a[data-mh-confirm-cancel]');

    if (typeof dialog.showModal === 'function') {
        if (dialog.open) {
            dialog.close();
        }
        dialog.showModal();
    }

    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        if (cancel) {
            window.location.assign(cancel.href);
        }
    });

    dialog.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented) {
            return;
        }
        for (const button of form.querySelectorAll('button[type="submit"]')) {
            button.disabled = true;
        }
    });
})();
