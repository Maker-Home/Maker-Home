// Adding and editing in a modal, and "are you sure" boxes as one (docs/design.md SEC-18). A modal is a
// form's own page shown over the page it was opened from: the page of its own still works with script
// off, so this file is only an enhancement of it. The page shell draws one <dialog data-mh-modal>, and
// this is the only script that fills it.
//
// Open. A press of a link marked data-mh-modal fetches the link's page from the frontend, reads the
// answer as a document, takes the element marked data-mh-modal-body and moves its nodes into the dialog.
// Nothing is built from text: nodes are adopted from the parsed answer, never written as markup, and a
// script in it never runs. An answer with no such element (a sign-in page, a refusal, a fault) sends the
// browser to the link's page instead.
//
// Send. Save sends the form with the header MH-Modal, its buttons switched off, so a double press sends
// once. A form that holds a password field is never sent here: it is left to the browser, as an ordinary
// form, and so is a form marked data-mh-shown-once, whose answer shows a secret once and is always a
// page of its own. The answer is read by its status (App\Http\Middleware\AnswerModal): 204 with MH-Go
// is a save, or a reauthentication asked, and the modal closes before the browser goes there, so the page under it is drawn again by
// the server with its sentence, or with the one dialog that confirms it is you; a page that holds a
// data-mh-modal-body is the form refused, redrawn in the modal with the server's words and the focus on
// them; any other page (the forgery check, a limit, a fault) has its main part shown in the modal, with
// Close.
//
// A page that draws the answers of its own forms inside itself marks its body data-mh-modal-stays (an
// event's panel). While the dialog holds such a page, everything that follows a press stays in the dialog:
// a 204 whose MH-Go names the page the dialog was opened at, or the page it shows now, is fetched and
// drawn in the dialog in place of closing it, so the page under it is not drawn again; a link inside it
// to either page, or marked data-mh-modal, opens its page in the same dialog, a page that holds the
// dialog that confirms it is you excepted, which the browser goes to; and an element of it marked
// data-mh-check-again, the wait for a charge, has its link read again in the dialog after the seconds it
// names, a set number of times for one charge, as public/assets/checkAgain.js does on a page of its own.
//
// An "are you sure" box (a <details data-mh-confirm-action>) shows its own body in the dialog, and gets
// it back when the dialog closes; its form is sent as an ordinary form. Such a box inside a page the
// dialog shows opens in place, and its Keep it closes the box alone.
// A box marked data-mh-confirm-action-opens, which the server draws open where its answer asks the
// person to confirm, is shown in the dialog as the page is drawn.
//
// Opening adds one step to the browser's history, at the same address: Back closes the modal, and so do
// Cancel and Keep it. A page whose body is marked data-mh-modal-address, an event's own page, adds that
// step at its own address instead, so the address shown while it is open opens the same thing when it is
// copied, and Back still closes it. Escape and a press outside close it only while nothing was typed into it, so
// nothing typed is lost by a slip. While the dialog that confirms it is you is open, nothing opens here.
// It stores nothing, and talks to no address but the frontend's own.
'use strict';

(() => {
    const dialog = document.querySelector('dialog[data-mh-modal]');
    const frame = dialog ? dialog.querySelector('[data-mh-modal-content]') : null;
    if (!dialog || !frame || typeof dialog.showModal !== 'function' || typeof fetch !== 'function' || typeof DOMParser !== 'function') {
        return;
    }

    /** The header a form or a page asked for a modal is sent with. */
    const MODAL_HEADER = 'MH-Modal';

    /** The header of a 204 that says where the browser goes next. */
    const GO_HEADER = 'MH-Go';

    /** How many times one charge is read again in the dialog by itself. */
    const MOST_CHECKS = 20;

    /** What the dialog shows now: a form's page, a confirm box's body, or an answer with Close. */
    let shown = null;

    /** The confirm box whose body the dialog holds, to give it back to. */
    let lent = null;

    /** What had the focus before the dialog opened, to give it back to. */
    let opener = null;

    /** Whether a step was added to the history for the dialog. */
    let stepped = false;

    /** Whether something was typed into the dialog since it opened. */
    let typed = false;

    /** Whether a page is being fetched or a form sent now. */
    let busy = false;

    /** Whether the dialog is being closed by this script. */
    let closing = false;

    /** The address the dialog was opened at, where its page draws its own answers; null otherwise. */
    let home = null;

    /** The address of the page the dialog shows now, where it was opened at one that stays. */
    let current = null;

    /** The timer that reads the wait for a charge again; null for none. */
    let again = null;

    /** How many times each charge was read again in the dialog, by the charge. */
    const checks = new Map();

    /**
     * Whether the dialog that confirms it is you is open.
     *
     * @returns {boolean}
     */
    const confirming = () => document.querySelector('dialog[data-mh-confirm][open]') !== null;

    /**
     * Whether an address is the frontend's own.
     *
     * @param {string} address The address.
     * @returns {boolean}
     */
    const ownAddress = (address) => {
        try {
            return new URL(address, window.location.href).origin === window.location.origin;
        } catch {
            return false;
        }
    };

    /**
     * Whether two addresses name the same page of the frontend: the same origin and path, whatever the
     * query.
     *
     * @param {string} one An address.
     * @param {string|null} other Another, or null.
     * @returns {boolean}
     */
    const samePage = (one, other) => {
        if (other === null) {
            return false;
        }
        try {
            const first = new URL(one, window.location.href);
            const second = new URL(other, window.location.href);
            return first.origin === second.origin && first.pathname === second.pathname;
        } catch {
            return false;
        }
    };

    /**
     * Whether an address is one the dialog draws in itself: it holds a page that stays, and the address
     * is the page it was opened at or the one it shows now.
     *
     * @param {string} address The address.
     * @returns {boolean}
     */
    const staysHere = (address) => home !== null && ownAddress(address) && (samePage(address, home) || samePage(address, current));

    /**
     * The answer read as a document, when it is a page.
     *
     * @param {Response} answer The answer.
     * @returns {Promise<Document|null>}
     */
    const pageOf = async (answer) => {
        if (!(answer.headers.get('Content-Type') || '').includes('text/html')) {
            return null;
        }
        return new DOMParser().parseFromString(await answer.text(), 'text/html');
    };

    /**
     * The submit buttons of a form.
     *
     * @param {HTMLFormElement} form The form.
     * @returns {Array<HTMLButtonElement|HTMLInputElement>}
     */
    const submitButtons = (form) => Array.from(form.elements).filter((element) =>
        (element instanceof HTMLButtonElement || element instanceof HTMLInputElement) && element.type === 'submit');

    /**
     * Put the focus where a person starts: the refusal, or the first field, or the dialog's title.
     */
    const placeFocus = () => {
        const refusal = frame.querySelector('[data-mh-modal-refusal]');
        const field = frame.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
        const start = refusal || (shown === 'confirm' ? frame.querySelector('[data-mh-modal-close]') : field) || frame.querySelector('h1, h2');
        if (start instanceof HTMLElement) {
            if (!start.hasAttribute('tabindex') && !start.matches('a, button, input, select, textarea')) {
                start.setAttribute('tabindex', '-1');
            }
            start.focus();
        }
    };

    /**
     * Stop reading the wait for a charge again.
     */
    const stopAgain = () => {
        if (again !== null) {
            window.clearTimeout(again);
            again = null;
        }
    };

    /**
     * Where the dialog shows the wait for a charge, read its link again in the dialog after the seconds
     * it names, until the charge has been read the set number of times; then the link is left to be
     * pressed.
     */
    const watchAgain = () => {
        const marked = home === null ? null : frame.querySelector('[data-mh-check-again]');
        const link = marked ? marked.querySelector('a[href]') : null;
        const seconds = marked ? Number(marked.getAttribute('data-mh-check-again')) : 0;
        if (!(link instanceof HTMLAnchorElement) || !(seconds > 0) || !staysHere(link.href)) {
            return;
        }
        const charge = marked.getAttribute('data-mh-check-again-for') || '';
        const count = checks.get(charge) || 0;
        if (!(count < MOST_CHECKS)) {
            return;
        }
        checks.set(charge, count + 1);
        again = window.setTimeout(() => {
            again = null;
            if (dialog.open && link.isConnected && !busy) {
                readInto(link.href);
            }
        }, seconds * 1000);
    };

    /**
     * Show nodes in the dialog, opening it where it is closed. A form redrawn after a refusal keeps
     * what was typed, so it still closes only by Cancel.
     *
     * @param {'page'|'confirm'|'answer'} type What is shown.
     * @param {Node[]} nodes The nodes, adopted into this document.
     * @param {string|null} titleId The id of the title among them.
     * @param {string|null} address The address the step added to the history shows, where the page asks
     *     for its own; null for the address of the page under the dialog.
     */
    const show = (type, nodes, titleId, address = null) => {
        stopAgain();
        frame.replaceChildren(...nodes);
        shown = type;
        if (titleId && frame.querySelector(`[id="${CSS.escape(titleId)}"]`)) {
            dialog.setAttribute('aria-labelledby', titleId);
            dialog.removeAttribute('aria-label');
        } else {
            dialog.removeAttribute('aria-labelledby');
            dialog.setAttribute('aria-label', document.title);
        }
        if (!dialog.open) {
            typed = false;
            opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            dialog.showModal();
            window.history.pushState({ mhModal: true }, '', address && ownAddress(address) ? address : window.location.href);
            stepped = true;
        }
        placeFocus();
        watchAgain();
    };

    /**
     * Empty the dialog and close it, giving a confirm box its body back and the focus to what had it.
     */
    const finish = () => {
        stopAgain();
        home = null;
        current = null;
        closing = true;
        if (dialog.open) {
            dialog.close();
        }
        closing = false;
        if (lent) {
            lent.box.append(lent.body);
            lent = null;
        }
        frame.replaceChildren();
        shown = null;
        typed = false;
        busy = false;
        if (opener && opener.isConnected) {
            opener.focus();
        }
        opener = null;
    };

    /**
     * Close the dialog as Back does: the step it added to the history is taken back, and closing follows.
     */
    const close = () => {
        if (stepped) {
            window.history.back();
            return;
        }
        finish();
    };

    /**
     * Close the dialog and go to an address, in place of the step the dialog added.
     *
     * @param {string} address Where to go.
     */
    const go = (address) => {
        const replace = stepped;
        stepped = false;
        finish();
        if (replace) {
            window.location.replace(address);
        } else {
            window.location.assign(address);
        }
    };

    /**
     * Take the nodes of an element of a parsed answer into this document.
     *
     * @param {Element} element The element.
     * @returns {Node[]}
     */
    const adopted = (element) => Array.from(element.childNodes).map((node) => document.adoptNode(node));

    /**
     * Show a page that is not a form's in the dialog: its main part, with Close.
     *
     * @param {Document} page The page.
     */
    const showAnswer = (page) => {
        const main = page.querySelector('main') || page.body;
        const nodes = adopted(main);
        const footer = document.createElement('footer');
        footer.className = 'mh-modal__actions';
        const closer = document.createElement('button');
        closer.type = 'button';
        closer.className = 'btn btn-primary';
        closer.dataset.mhModalClose = '';
        closer.textContent = 'Close';
        footer.append(closer);
        const body = document.createElement('div');
        body.className = 'mh-modal__answer';
        body.append(...nodes);
        const heading = body.querySelector('h1, h2');
        show('answer', [body, footer], heading && heading.id ? heading.id : null);
    };

    /**
     * Show a sentence at the top of the dialog, made with text alone: that the answer did not arrive.
     */
    const showLost = () => {
        const note = document.createElement('div');
        note.className = 'alert alert-danger';
        note.setAttribute('role', 'alert');
        note.dataset.mhModalRefusal = '';
        note.textContent = 'The answer did not arrive, so it may have gone through. Look before you send it again.';
        frame.prepend(note);
        placeFocus();
    };

    /**
     * Open a form's page in the dialog.
     *
     * @param {HTMLAnchorElement} link The link to it.
     */
    const openPage = async (link) => {
        busy = true;
        let page = null;
        try {
            const answer = await fetch(link.href, { headers: { [MODAL_HEADER]: '1', Accept: 'text/html' }, credentials: 'same-origin' });
            page = answer.status === 200 ? await pageOf(answer) : null;
        } catch {
            page = null;
        }
        busy = false;
        const body = page ? page.querySelector('[data-mh-modal-body]') : null;
        if (!body) {
            window.location.assign(link.href);
            return;
        }
        home = body.hasAttribute('data-mh-modal-stays') ? link.href : null;
        current = home;
        show('page', adopted(body), body.getAttribute('data-mh-modal-title-id'), body.hasAttribute('data-mh-modal-address') ? link.href : null);
    };

    /**
     * Fetch a page into the dialog that is open, in place of what it shows: a page the dialog draws its
     * answers in. An answer with no body for it, or one that holds the dialog that confirms it is you,
     * sends the browser to the page instead.
     *
     * @param {string} address The page.
     */
    const readInto = async (address) => {
        busy = true;
        let answer = null;
        let page = null;
        try {
            answer = await fetch(address, { headers: { [MODAL_HEADER]: '1', Accept: 'text/html' }, credentials: 'same-origin' });
            page = answer.status === 200 ? await pageOf(answer) : null;
        } catch {
            page = null;
        }
        busy = false;
        const body = page ? page.querySelector('[data-mh-modal-body]') : null;
        if (!body || page.querySelector('[data-mh-confirm]') || !dialog.open) {
            go(address);
            return;
        }
        current = answer && answer.url ? answer.url : address;
        typed = false;
        show('page', adopted(body), body.getAttribute('data-mh-modal-title-id'));
    };

    /**
     * Send a form of the dialog and read the answer.
     *
     * @param {HTMLFormElement} form The form.
     * @param {HTMLElement|null} submitter The button pressed.
     */
    const send = async (form, submitter) => {
        busy = true;
        let data;
        try {
            data = new FormData(form, submitter);
        } catch {
            data = new FormData(form);
            if (submitter instanceof HTMLButtonElement && submitter.name) {
                data.append(submitter.name, submitter.value);
            }
        }
        for (const button of submitButtons(form)) {
            button.disabled = true;
        }
        const multipart = form.enctype === 'multipart/form-data';
        let answer;
        try {
            answer = await fetch(form.action, {
                method: 'POST',
                headers: { [MODAL_HEADER]: '1', Accept: 'text/html' },
                body: multipart ? data : new URLSearchParams(data),
                credentials: 'same-origin',
            });
        } catch {
            busy = false;
            for (const button of submitButtons(form)) {
                button.disabled = false;
            }
            showLost();
            return;
        }
        const goTo = answer.headers.get(GO_HEADER);
        if (answer.status === 204 && goTo) {
            if (staysHere(goTo)) {
                busy = false;
                readInto(goTo);
                return;
            }
            go(goTo);
            return;
        }
        const page = await pageOf(answer);
        busy = false;
        const body = page ? page.querySelector('[data-mh-modal-body]') : null;
        if (body) {
            if (home !== null && answer.url) {
                current = answer.url;
            }
            show('page', adopted(body), body.getAttribute('data-mh-modal-title-id'));
            return;
        }
        if (page) {
            showAnswer(page);
            return;
        }
        window.location.assign(answer.url || form.action);
    };

    /**
     * Lend a confirm box's body to the dialog.
     *
     * @param {HTMLDetailsElement} box The box.
     */
    const openConfirm = (box) => {
        const body = box.querySelector('[data-mh-confirm-action-body]');
        if (!body) {
            return;
        }
        box.open = false;
        lent = { box, body };
        show('confirm', [body], body.getAttribute('data-mh-modal-title-id'));
    };

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }
        const closer = target.closest('[data-mh-modal-close]');
        const box = closer ? closer.closest('details[data-mh-confirm-action]') : null;
        if (closer && box instanceof HTMLDetailsElement && shown === 'page' && frame.contains(box)) {
            event.preventDefault();
            box.open = false;
            return;
        }
        if (closer && dialog.contains(closer)) {
            event.preventDefault();
            close();
            return;
        }
        if (dialog.open && home !== null && shown === 'page') {
            const inside = target.closest('a[href]');
            if (inside instanceof HTMLAnchorElement && frame.contains(inside) && !inside.target && !inside.hasAttribute('download')
                && !(inside.getAttribute('href') || '').startsWith('#') && ownAddress(inside.href) && (inside.hasAttribute('data-mh-modal') || staysHere(inside.href))) {
                event.preventDefault();
                if (!busy) {
                    readInto(inside.href);
                }
            }
            return;
        }
        if (dialog.open || confirming()) {
            return;
        }
        const link = target.closest('a[data-mh-modal]');
        if (link instanceof HTMLAnchorElement && ownAddress(link.href)) {
            event.preventDefault();
            if (!busy) {
                openPage(link);
            }
            return;
        }
        const summary = target.closest('details[data-mh-confirm-action] > summary');
        if (summary && summary.parentElement instanceof HTMLDetailsElement) {
            event.preventDefault();
            openConfirm(summary.parentElement);
        }
    });

    // The capture phase runs before the script that sends every form once (assets/sendOnce.js), which
    // leaves alone a sending this one has taken.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !dialog.open || !frame.contains(form) || shown !== 'page') {
            return;
        }
        if (form.method !== 'post' || form.querySelector('input[type="password"]') || form.hasAttribute('data-mh-shown-once') || !ownAddress(form.action)) {
            return;
        }
        event.preventDefault();
        if (busy) {
            return;
        }
        send(form, event.submitter instanceof HTMLElement ? event.submitter : null);
    }, true);

    frame.addEventListener('input', () => {
        typed = true;
    });

    frame.addEventListener('change', () => {
        typed = true;
    });

    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        if (!typed && !busy) {
            close();
        }
    });

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog && !typed && !busy) {
            close();
        }
    });

    // The browser may close a modal itself on a second Escape. What was typed is never dropped so: the
    // dialog is opened again; otherwise it is closed as Back closes it.
    dialog.addEventListener('close', () => {
        if (closing || shown === null) {
            return;
        }
        if (typed || busy) {
            dialog.showModal();
            return;
        }
        close();
    });

    window.addEventListener('popstate', () => {
        if (stepped) {
            stepped = false;
            finish();
        }
    });

    const opens = document.querySelector('details[data-mh-confirm-action][data-mh-confirm-action-opens]');
    if (opens instanceof HTMLDetailsElement && !confirming()) {
        openConfirm(opens);
    }

    window.addEventListener('pageshow', (event) => {
        if (event.persisted && dialog.open) {
            stepped = false;
            finish();
        }
    });
})();
