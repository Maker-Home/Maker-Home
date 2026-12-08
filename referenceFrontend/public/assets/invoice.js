// The invoice's pages, the admin's (resources/views/admin/money/invoices/show.blade.php) and the
// member's (resources/views/portal/payments/invoice.blade.php), and no other page, load this file
// (docs/design.md PAY-13). Print stands in the page's head drawn hidden, since it needs script; this file
// shows it as the page is drawn and as a part that holds it is redrawn in place (the event mh:parts), and
// a press prints the page, whose stylesheet (public/assets/invoice.css) prints the invoice document alone.
// The browser's own Print does the same.
'use strict';

(() => {
    const show = () => {
        for (const print of document.querySelectorAll('[data-mh-invoice-print]')) {
            if (print instanceof HTMLButtonElement && print.hidden) {
                print.hidden = false;
                print.addEventListener('click', () => window.print());
            }
        }
    };

    show();
    document.addEventListener('mh:parts', show);
})();
