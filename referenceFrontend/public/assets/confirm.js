// The script of the dialog that confirms it is you (docs/design.md SEC-18, SEC-59, D200). The server
// draws the dialog open, as a box at the top of the page, with an ordinary form for each way, so that
// it works without this file. Here it is opened as a modal over the page, and Escape follows its Cancel
// link, which drops what waited. A form of the dialog is sent once by the script every page loads
// (public/assets/sendOnce.js), as every form is. It loads nothing, stores nothing and talks to no
// address.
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
})();
