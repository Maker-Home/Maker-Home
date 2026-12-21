// Adding and editing in a modal, and "are you sure" boxes as one (docs/design.md SEC-18). A modal is a
// form's own page shown over the page it was opened from: the page of its own still works with script
// off, so this file is only an enhancement of it. The page shell draws one <dialog data-mh-modal>, and
// this is the only script that fills it.
//
// Open. A press of a link marked data-mh-modal fetches the link's page from the frontend, reads the
// answer as a document, takes the element marked data-mh-modal-body and moves its nodes into the dialog.
// The dialog takes the width that element asks for: one marked data-mh-modal-width="full" (<x-modal-page
// width="full">) gives the dialog the same mark, which the stylesheet makes most of a desktop screen;
// anything else is shown at the reading width.
// Nothing is built from text: nodes are adopted from the parsed answer, never written as markup, and a
// script in it never runs. An answer of 200 with no such element (a sign-in page) sends the
// browser to the link's page instead. A read refused or failed (any status but 200, or no answer) opens
// the dialog all the same, on the answer's main part where it is a page, the refusal's words ("Too many
// attempts"), or else on the one sentence for a read that failed, with Close, and the page under it stays;
// with script off the link's own page is loaded. A form sent with GET and marked data-mh-modal opens the same way,
// at the address its fields make (lines chosen by their boxes), so with script off it is that page.
//
// Send. Save sends the form with the header MH-Modal, its buttons switched off, so a double press sends
// once. A form that holds a password field is never sent here: it is left to the browser, as an ordinary
// form, and so is a form marked data-mh-shown-once, whose answer shows a secret once and is always a
// page of its own. The answer is read by its status (App\Http\Middleware\RespondToModal): 204 with MH-Go
// is a save, or a reauthentication asked. Where the link that opened the modal names parts of the page
// under it (data-mh-target) and MH-Go is that page, the modal closes and public/assets/parts.js redraws
// those parts from it, with its sentence as a notice (the event mh:redraw); otherwise the modal closes
// before the browser goes there, so the page is drawn again by the server with its sentence, or with the
// one dialog that confirms it is you. A form of the dialog marked data-mh-step (a count up or down on a
// sheet) is a step: its save reads the dialog's own page again in the dialog, and the modal stays open.
// A page that holds a
// data-mh-modal-body is the form refused, redrawn in the modal with the server's words and the focus on
// them; any other page (the forgery check, a limit, a fault) has its main part shown in the modal, with
// Close. A request the web server refused whole as too large (413) leaves the form in the dialog, ready to
// send again, and public/assets/parts.js draws beside its file field that the file did not arrive (the
// event mh:file-not-arrived on the form).
//
// A page that draws the answers of its own forms inside itself marks its body data-mh-modal-stays (the
// member's page of a program). While the dialog holds such a page, everything that follows a press stays in the dialog:
// a 204 whose MH-Go names the page the dialog was opened at, or the page it shows now, is fetched and
// drawn in the dialog in place of closing it; a link inside it
// to either page, or marked data-mh-modal, opens its page in the same dialog, a page that holds the
// dialog that confirms it is you excepted, which the browser goes to; a search of it, a form sent with
// GET to either page (a page that finds a person), is read into the dialog at the address the form
// makes, its pages as well; and a part of it that is a wait for
// a charge (data-mh-read-again with its seconds, data-mh-read-again-for with the charge) has the page
// the dialog shows read again in the dialog after those seconds, a set number of times for one charge,
// as public/assets/parts.js reads it on a page of its own.
// When a modal in which something was saved, by a step or by a page that stays, closes, the parts its
// opener names are redrawn; so are they when it showed a page whose body is marked data-mh-modal-changes, a
// page whose read itself changes what the page under it shows (a thread of messages, which its read marks
// read).
//
// An "are you sure" box (a <details data-mh-confirm-action>) shows its own body in the dialog, and gets
// it back when the dialog closes; its form is sent as an ordinary form, or, where it names parts
// (data-mh-target), by public/assets/parts.js, which closes the dialog (mh:modal-close) or hands its
// place to a page (mh:modal-go) once it is answered. Such a box inside a page the dialog shows opens in
// place, and its Keep it closes the box alone. A box marked data-mh-confirm-action-opens, which the
// server draws open where its answer asks the person to confirm, is shown in the dialog as the page is
// drawn, or as the parts that hold it are redrawn (mh:parts). The dialog names what opened it, by the id
// of the opener or its nearest ancestor with one, in data-mh-opened-from, so the parts' script puts the
// focus back there. Once it has closed and given the focus back, it fires mh:modal-closed, and only
// then asks for its opener's parts to be redrawn, so the history has come back to the page under it.
//
// Opening adds one step to the browser's history, at the same address: Back closes the modal, and so do
// Cancel and Keep it. A page whose body is marked data-mh-modal-address, the member's page of a program, adds that
// step at its own address instead, so the address shown while it is open opens the same thing when it is
// copied, and Back still closes it. Escape and a press outside close it only while nothing was typed into it, so
// nothing typed is lost by a slip. While the dialog that confirms it is you is open, nothing opens here.
// Content that declares a widget (data-mh-widget) is opened as a page of its own where this page was not
// served able to draw one (no data-mh-widgets on its body), as a page the browser kept from before.
// Each time the dialog shows nodes it fires mh:modal-shown, so a widget its content declares is drawn
// (public/assets/widgets.js), and mh:modal-closed once it closes, so the widget is removed.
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

    /** What the dialog says where a form's page could not be read: no answer came, or one with no words to show. */
    const NOT_READ = 'This could not be opened just now. Close it and try again in a moment.';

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

    /** The parts of the page under the dialog its opener names, to redraw; null where it names none. */
    let targets = null;

    /** The address of the page under the dialog, as it was opened. */
    let under = null;

    /** The address of the form's page the dialog was opened at. */
    let openedAt = null;

    /** Whether something was saved in the dialog that stays open, by a step or a page that stays. */
    let saved = false;

    /** The parts to redraw once the dialog has closed and the history has come back; null for none. */
    let pending = null;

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
     * The parts an opener names, where the parts' script can redraw them; null otherwise.
     *
     * @param {Element} element The link or the box that opens the dialog.
     * @returns {string[]|null}
     */
    const targetsOf = (element) => {
        const ids = (element.getAttribute('data-mh-target') || '').split(/\s+/).filter((id) => id !== '');
        return ids.length > 0 && !element.hasAttribute('data-mh-page') && document.documentElement.hasAttribute('data-mh-parts') ? ids : null;
    };

    /**
     * Name what opened the dialog, by its id or its nearest ancestor's with one.
     *
     * @param {Element} element The opener.
     */
    const nameOpener = (element) => {
        const named = element.closest('[id]');
        if (named) {
            dialog.setAttribute('data-mh-opened-from', named.id);
        } else {
            dialog.removeAttribute('data-mh-opened-from');
        }
    };

    /**
     * Ask the parts' script to redraw the opener's parts from the page under the dialog.
     *
     * @param {{ids: string[], address: string, control: (Element|null)}} redraw What to redraw, and from where.
     */
    const askRedraw = (redraw) => {
        document.dispatchEvent(new CustomEvent('mh:redraw', { detail: redraw }));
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
     * Where the dialog shows the wait for a charge, read the page it shows again in the dialog after the
     * seconds the wait names, until the charge has been read the set number of times; then its link is
     * left to be pressed.
     */
    const watchAgain = () => {
        const marked = home === null ? null : frame.querySelector('[data-mh-read-again][data-mh-read-again-for]');
        const address = current;
        const seconds = marked ? Number(marked.getAttribute('data-mh-read-again')) : 0;
        if (address === null || !(seconds > 0) || !staysHere(address)) {
            return;
        }
        const charge = marked.getAttribute('data-mh-read-again-for') || '';
        const count = checks.get(charge) || 0;
        if (!(count < MOST_CHECKS)) {
            return;
        }
        checks.set(charge, count + 1);
        again = window.setTimeout(() => {
            again = null;
            if (dialog.open && marked.isConnected && !busy) {
                readInto(address);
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
     * @param {string|null} width The width the page asks for (data-mh-modal-width, `full`); null for the
     *     reading width every other thing is shown at.
     */
    const show = (type, nodes, titleId, address = null, width = null) => {
        stopAgain();
        frame.replaceChildren(...nodes);
        shown = type;
        if (width === 'full') {
            dialog.setAttribute('data-mh-modal-width', width);
        } else {
            dialog.removeAttribute('data-mh-modal-width');
        }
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
        document.dispatchEvent(new CustomEvent('mh:modal-shown'));
    };

    /**
     * Empty the dialog and close it, giving a confirm box its body back and the focus to what had it.
     */
    const finish = () => {
        stopAgain();
        const redraw = pending || (saved && targets !== null && under !== null ? { ids: targets, address: under, control: opener } : null);
        pending = null;
        home = null;
        current = null;
        targets = null;
        under = null;
        openedAt = null;
        saved = false;
        dialog.removeAttribute('data-mh-opened-from');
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
            // A line of a dropdown button that opened a box sits in a list closed since: its button takes the focus.
            const dropdown = opener.closest('details.mh-dropdown');
            const back = dropdown instanceof HTMLDetailsElement && !dropdown.open ? dropdown.querySelector(':scope > summary') : opener;
            if (back instanceof HTMLElement) {
                back.focus();
            }
        }
        opener = null;
        document.dispatchEvent(new CustomEvent('mh:modal-closed'));
        if (redraw !== null) {
            askRedraw(redraw);
        }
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
        saved = false;
        pending = null;
        finish();
        if (replace) {
            window.location.replace(address);
        } else {
            window.location.assign(address);
        }
    };

    /**
     * Close the dialog after a save and have the parts its opener names redrawn from the page it saved
     * to, which is the page under it, once the dialog has closed and the history has come back to that
     * page (a dialog opened at an address of its own adds a step there).
     *
     * @param {string} address The page under the dialog, as the save named it.
     */
    const closeAndRedraw = (address) => {
        pending = { ids: targets, address, control: opener };
        saved = false;
        targets = null;
        close();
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
        showClosable(adopted(main));
    };

    /**
     * Show nodes in the dialog with Close under them, as an answer that is not a form's.
     *
     * @param {Node[]} nodes The nodes.
     */
    const showClosable = (nodes) => {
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
     * Whether this page can draw the widgets a content declares (public/assets/widgets.js): it can where
     * it declares none, or where the page was served able to, marked data-mh-widgets on its body, with the
     * widget's service allowed by its policy. A page kept from before a widget was asked cannot, and the
     * content is then opened as a page of its own, whose answer carries the right policy.
     *
     * @param {Element} body The content.
     * @returns {boolean}
     */
    const drawsWidgets = (body) => body.querySelector('[data-mh-widget]') === null || document.body.hasAttribute('data-mh-widgets');

    /**
     * Open a form's page in the dialog.
     *
     * @param {HTMLElement} link The link to it, or the form sent with GET that asks it.
     * @param {string} address The page's address: the link's, or the one the form makes.
     */
    const openPage = async (link, address) => {
        busy = true;
        let status = 0;
        let page = null;
        try {
            const answer = await fetch(address, { headers: { [MODAL_HEADER]: '1', Accept: 'text/html' }, credentials: 'same-origin' });
            status = answer.status;
            page = await pageOf(answer);
        } catch {
            page = null;
        }
        busy = false;
        if (status !== 200) {
            refusedRead(link, page);
            return;
        }
        const body = page ? page.querySelector('[data-mh-modal-body]') : null;
        if (!body || !drawsWidgets(body)) {
            window.location.assign(address);
            return;
        }
        home = body.hasAttribute('data-mh-modal-stays') ? address : null;
        current = home;
        targets = targetsOf(link);
        under = window.location.href;
        openedAt = address;
        saved = body.hasAttribute('data-mh-modal-changes');
        nameOpener(link);
        show('page', adopted(body), body.getAttribute('data-mh-modal-title-id'), body.hasAttribute('data-mh-modal-address') ? address : null, body.getAttribute('data-mh-modal-width'));
    };

    /**
     * Open the dialog on a read of a form's page that was refused or failed, and leave the page under it as
     * it is: the answer's main part where it is a page, which holds the refusal's words ("Too many
     * attempts"), and otherwise the one sentence for a read that failed; with Close, and nothing to redraw.
     *
     * @param {HTMLElement} link The link to the page, or the form sent with GET that asked it.
     * @param {Document|null} page The answer, where it was a page.
     */
    const refusedRead = (link, page) => {
        home = null;
        current = null;
        targets = null;
        under = window.location.href;
        openedAt = null;
        saved = false;
        nameOpener(link);
        const main = page ? page.querySelector('main') : null;
        if (main !== null && (main.textContent || '').trim() !== '') {
            showAnswer(page);
            return;
        }
        const note = document.createElement('p');
        note.setAttribute('role', 'alert');
        note.dataset.mhModalRefusal = '';
        note.textContent = NOT_READ;
        showClosable([note]);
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
        if (!body || page.querySelector('[data-mh-confirm]') || !dialog.open || !drawsWidgets(body)) {
            go(address);
            return;
        }
        current = answer && answer.url ? answer.url : address;
        typed = false;
        if (body.hasAttribute('data-mh-modal-changes')) {
            saved = true;
        }
        show('page', adopted(body), body.getAttribute('data-mh-modal-title-id'), null, body.getAttribute('data-mh-modal-width'));
    };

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

    /**
     * A form's own address, whole, read from its attribute: a field named `action` hides the property.
     *
     * @param {HTMLFormElement} form The form.
     * @returns {string}
     */
    const actionOf = (form) => new URL(form.getAttribute('action') || window.location.href, document.baseURI).href;

    /**
     * The address a search of the dialog asks: its form's address, with what the form holds as the query.
     *
     * @param {HTMLFormElement} form The form, sent with GET.
     * @param {HTMLElement|null} submitter The button pressed.
     * @returns {string}
     */
    const searched = (form, submitter) => {
        let data;
        try {
            data = new FormData(form, submitter);
        } catch {
            data = new FormData(form);
        }
        const address = new URL(actionOf(form));
        address.search = new URLSearchParams(Array.from(data, ([name, value]) => [name, typeof value === 'string' ? value : ''])).toString();
        return address.href;
    };

    /**
     * Send a form of the dialog and read the answer: to the address the pressed button names where it
     * names one (formaction, as a Preview beside Save does), else the form's.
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
            answer = await fetch(submitter instanceof HTMLButtonElement && submitter.hasAttribute('formaction') ? submitter.formAction : actionOf(form), {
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
        if (answer.status === 413) {
            busy = false;
            for (const button of submitButtons(form)) {
                button.disabled = false;
            }
            form.dispatchEvent(new CustomEvent('mh:file-not-arrived', { bubbles: true }));
            return;
        }
        const goTo = answer.headers.get(GO_HEADER);
        if (answer.status === 204 && goTo) {
            if (staysHere(goTo)) {
                busy = false;
                saved = true;
                readInto(goTo);
                return;
            }
            if (form.hasAttribute('data-mh-step') && openedAt !== null) {
                busy = false;
                saved = true;
                readInto(current || openedAt);
                return;
            }
            if (targets !== null && samePage(goTo, under)) {
                busy = false;
                closeAndRedraw(goTo);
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
            show('page', adopted(body), body.getAttribute('data-mh-modal-title-id'), null, body.getAttribute('data-mh-modal-width'));
            return;
        }
        if (page) {
            showAnswer(page);
            return;
        }
        window.location.assign(answer.url || actionOf(form));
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
        nameOpener(box);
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
                openPage(link, link.href);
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
        if (form instanceof HTMLFormElement && methodOf(form) === 'get' && form.hasAttribute('data-mh-modal') && !dialog.open && !confirming() && ownAddress(actionOf(form))) {
            event.preventDefault();
            if (!busy) {
                openPage(form, searched(form, event.submitter instanceof HTMLElement ? event.submitter : null));
            }
            return;
        }
        if (!(form instanceof HTMLFormElement) || !dialog.open || !frame.contains(form) || shown !== 'page') {
            return;
        }
        if (methodOf(form) === 'get' && staysHere(actionOf(form))) {
            event.preventDefault();
            if (!busy) {
                readInto(searched(form, event.submitter instanceof HTMLElement ? event.submitter : null));
            }
            return;
        }
        if (methodOf(form) !== 'post' || form.querySelector('input[type="password"]:not([data-mh-device-secret])') || form.hasAttribute('data-mh-shown-once') || !ownAddress(actionOf(form))) {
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

    // The parts' script closes the dialog once a confirm box sent from it is answered, or sends the
    // browser to a page in its place.
    document.addEventListener('mh:modal-close', () => {
        if (dialog.open) {
            close();
        }
    });

    document.addEventListener('mh:modal-go', (event) => {
        const address = event instanceof CustomEvent && event.detail ? event.detail.address : null;
        if (typeof address === 'string' && ownAddress(address)) {
            go(address);
        }
    });

    // A box the server drew open in a part just redrawn is shown in the dialog, as one drawn with the page is.
    document.addEventListener('mh:parts', (event) => {
        const ids = event instanceof CustomEvent && event.detail && Array.isArray(event.detail.ids) ? event.detail.ids : [];
        if (dialog.open || confirming()) {
            return;
        }
        for (const id of ids) {
            const part = document.getElementById(id);
            const box = part ? part.querySelector('details[data-mh-confirm-action][data-mh-confirm-action-opens]') : null;
            if (box instanceof HTMLDetailsElement) {
                openConfirm(box);
                return;
            }
        }
    });
})();
