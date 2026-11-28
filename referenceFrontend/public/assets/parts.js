// A press acts in place: the one script that redraws the parts of a page (docs/codingStandards.md, Pages).
// The page shell loads it on every page, and it does nothing on a page that declares nothing.
//
// What a view declares. A part is an element with an id and the mark data-mh-part: a list, a card, a
// panel. A form or a link names the parts its answer redraws in data-mh-target, as ids of this page. A
// form that is a page by the rules (a sign-in secret, a payment, a step of a flow, an answer shown once,
// signing out) is marked data-mh-page, and is never taken here; neither is a form that holds a password
// or a passkey's field, or one marked data-mh-shown-once or data-mh-sign-out. A part marked
// data-mh-read-again reads itself again after its seconds, and one marked data-mh-reveal is scrolled to
// and focused when an answer first draws it. The done line and the page's refusal are marked
// data-mh-notice. The page's layout marks <body> with data-mh-layout, naming the layout the server drew
// it in (resources/views/components/layouts/page.blade.php), which no script changes.
//
// A part that reads itself again may name other parts in data-mh-target, which are redrawn from the same
// answer. The read waits while a dialog or a box is open, while the focus is in a field of a part it
// would redraw (something a person types or chooses in; a button or the part itself holding the focus
// does not hold it), while the tab is hidden and while a press works; after the redraw the focus is put
// back on the same control, by its id, or else, where it is gone, disabled or hidden, on the part. An
// answer is drawn only where no press redrew its parts while it was out, so two parts reading on one page
// never drop each other's answers. A read that fails (no answer, an error status, an answer that is not
// this page) is tried again at the part's pace, the wait doubling with each failure in a row to no longer
// than five minutes, and back at its pace at the first read answered; a read redirected to another page
// of the frontend (the sign-in, a set-up) goes there, as a press on a link would, and one redirected
// elsewhere is a read that failed; an answer of this page that draws no such part stops its reads. A
// part may declare how long what it shows stays good without a read answered (data-mh-good-for, in
// seconds): once that long has passed by the browser's own elapsed time, answered or not, the part is
// drawn with the words of the template beside it that names it (template[data-mh-stale-for]). Such a
// read is quiet: it is sent with the header MH-Read-Again (beside MH-Target, the marks a request
// carries), and the frontend answers it without using up what was flashed for the next page and without
// writing the session (App\Http\Middleware\StartBrowserSession), so a read under way when a press is
// made never takes the press's done line or refusal from the press's own read. A read is no person's use
// of the sign-in, so the frontend renews nothing for it and starts nothing: one that can no longer read
// (the person has been away so long that the token ran out, the sign-in ended, or a role's powers need the
// second factor again) is answered 204 with the header MH-Read-Stopped (App\Support\QuietReadStop),
// which is checked before anything else of the answer. A wait meeting it loads the page whole, as at any
// answer that is not this page; every other part of the page stops reading, and AWAY is said once in a
// notice that stays. While the page is stopped no part starts reading again, until a press or a list is
// answered in place, which clears the stop and removes the notice. A part that is a wait for one thing to settle (a charge, a report's
// run) also names it in data-mh-read-again-for: it is a polite live region, so a screen reader hears what
// came of it; it is read at most MOST_READS times for that thing, counted in the tab's session storage,
// and then its link is left to be pressed by hand. An answer that no longer draws the part as a wait is
// drawn at once, so what came of it is never thrown away. An answer that still draws the wait carries
// nothing that can be lost: it is drawn only where nothing holds the read and the words of some part it
// redraws differ from that part's here, so the region is not said again with the same words, and
// otherwise it is dropped and read
// again. An answer that leads elsewhere, or that is not this page with the part, loads the page whole,
// so the person sees what came of it.
//
// A POST form with a target is sent with fetch and the header MH-Target, in the order the presses were
// made, with its own values and idempotency key as drawn, to the address, the method and the encoding
// the pressed button names where it names them (formaction, formmethod, formenctype), and to the parts it names in data-mh-target where it names some.
// A press that only shows something (a Preview), its button marked data-mh-shows-only, writes nothing: it
// is sent without the form's idempotency key, which stays unspent for the press that writes, and its form
// is free to be sent again once its round ends, whatever parts its answer drew. Its answer is read by its status, as
// App\Http\Middleware\AnswerModal gives it: 204 with MH-Go at this page is a save, and that page is
// fetched; a page at this address is a refusal, drawn from as it is; MH-Go at another page, or a
// redirect to one, is gone to; a page that holds the dialog that confirms it is you is gone to, so there
// is one dialog. Every page this script reads for itself carries MH-Target too, so the server keeps what
// it flashed for the load that follows where the page holds that dialog. Once the last press is answered, each named part is taken from the page by its id and
// its nodes are moved in: adopted from the parsed answer, never written as text, with every script,
// meta, base, object, embed and iframe with a srcdoc removed, and every attribute that names a handler
// or an address of javascript: removed. The sentences marked data-mh-notice go
// into the shell's one place for notices, and are not drawn again inside the parts.
//
// The notice. The page shell writes what the last write did, and a refusal that names no form, before
// the page's head (<x-notices>, each marked data-mh-notice). As the page loads, each
// sentence so marked is said in the shell's one place for notices, the live region (role="status"),
// and taken from the page; one that holds a way on (a button to sign in again) stays in the page. One
// success shows at a time, and leaves after NOTICE_MS unless the pointer or the focus is on it; a
// refusal is an alert (role="alert") and stays until it is closed. The focus never moves to a notice.
// With script off the sentence stays a line before the page's h1.
//
// A GET form with a target (the list's bar) and a link with one (a pager's link, a view) read the
// address they name, redraw their parts from it and add it to the history; Back redraws them from the
// address it comes back to, together with the parts of the entry it leaves. The address added is the one the list itself writes: a GET form with an id
// whose element in the answer says the address it stands at (data-mh-address, the list's bar) adds
// that, read from the answer before its nodes are moved in, with no empty field and its fields in the
// list's own order; a link adds the address it read. A link to another address of the frontend, as a
// page reached at two addresses has (an event's roster at each of its meetings), is drawn in place only
// where the answer is a page of the same shape, as a tab's page is checked below, and is loaded whole
// otherwise. A
// link inside the modal's dialog is the modal's, and is left to it. Each such read that is drawn, and each
// that Back or Forward draws, gives the browser's title the title of the page it read.
//
// A tab is a link with a target marked data-mh-tab (resources/views/components/tabs.blade.php). It
// reads the tab's page, which is another address of the frontend, and redraws from it the parts the tab
// names that this page holds: the strip (tabStrip), the region its tabs switch (tabPanel) and, where the
// page's header differs between its tabs, the header (tabHead). Everything else stays as it stands. It
// adds the tab's address to the history, and Back and Forward redraw the tab they come to, with
// whatever its region holds (a list's pages among it). A tab is
// left to the browser where this page marks no region; and the tab's page is loaded whole where it
// does not hold every one of those parts, or loads a script this page did not load, or is drawn in
// another layout (the mark data-mh-layout the server draws on <body>, which no script changes), or holds
// the header (tabHead) where this page does not or the other way round, or was reached by a redirect,
// since it is then not a page of the same strip. The pressed
// tab keeps its place on the screen and the focus; after Back or Forward the tab shown takes the focus
// where it was in the strip; either way, where the strip's top is then above the screen or under the
// page's fixed header, the strip is scrolled into view. A part that reads itself again in the region
// starts reading on the tab it is drawn in, and stops when the tab is left: a read under way when the
// address changes is dropped.
//
// While a press works, its button shows the kit's busy look and cannot be pressed again
// (assets/sendOnce.js switches it off), and each part it redraws is marked aria-busy. After the redraw
// the pressed control, or its nearest ancestor with an id, stands where it stood on the screen and holds
// the focus; where it is gone, the part that held it does, by its heading (the first heading shown in
// it, or the element its aria-labelledby, or that of the nearest element around it with one, names), or
// else the part itself, made focusable for that moment, once the modal's dialog has closed. For a press
// made in the modal's dialog, that is the part that held what opened it. Where that part was not
// redrawn, is gone or now draws nothing (no text and no control shown), the first part redrawn that draws
// something takes the focus; the focus is never left on the page's body. A part drawn as its contents
// (display: contents), which cannot hold the focus, gives it to the first thing shown in it. A part
// newly marked data-mh-reveal is scrolled to, below the page's fixed header (assets/app.css), and
// focused instead. Then the event mh:parts is fired on the document with the ids, so a
// part's own script can draw it again. Before a press's parts are moved in (not a part reading itself
// again), the event mh:page-read is fired on the document with the page fetched and the ids named, so a
// script may read what the page now draws outside the named parts, and may mark a named part of the
// fetched page before it moves in (public/assets/recordHead.js reads the form it holds).
//
// A row or an element of a part that shows when a thing was last seen marks itself data-mh-heartbeat,
// naming the thing, with the moment it was drawn with in data-mh-heartbeat-at, in seconds, blank where
// the thing was never seen. When the part is redrawn, an element whose thing the part drew before, with
// a moment now later than the one it was drawn with then or with none then, is given the class
// mh-heartbeat--beat, and its mark (.mh-heartbeat-mark, assets/app.css) beats once; one with the same
// moment, one blank now, and one the part did not draw before are drawn still. Nothing is kept but the
// moments on the elements themselves. With script off the mark is still.
//
// A press is never sent twice by this script. A press whose answer does not arrive within WAIT_MS says
// that it may have gone through, and the parts are read again; it never says to try again. An answer
// that came back and is neither a save nor a page this script can draw from (a fault, a refusal of
// access or of a limit, the session's token run out, an answer at another address or not a page) says
// so in a notice that stays, in the answer's own words where it has them, and the parts are read again.
// A named part the answer does not hold is left as it is, and a notice says to reload the page; what was
// already fetched is drawn and said, never fetched again. A press the web server refused whole as too
// large (413), which reached nothing behind it, says the sentence the form carries for a file that
// did not arrive (data-mh-file-not-arrived, with the largest file the frontend reads) beside
// each file field of the form that holds a file, and in a notice that stays; nothing is read again and
// the form can be sent again. A form of the modal's dialog refused so (assets/modal.js fires
// mh:file-not-arrived on it) has the same sentence drawn beside its file fields. Only where this script fails before anything
// is sent is the form sent as an ordinary form. With script off every form is an ordinary form.
//
// It meets public/assets/modal.js by events on the document: a modal whose opener names targets asks
// for them to be redrawn (mh:redraw), and a confirm box sent from the dialog closes it (mh:modal-close)
// or hands the dialog's place to a page (mh:modal-go). A page's own script that shows part of another
// page as a person types (assets/search.js) asks here for it (mh:read), and is handed the element
// cleaned as a part is. A page's own script that redraws parts of this page as a person types
// (assets/hardware/tablet.js) asks here too, naming the parts (mh:read with ids): they are drawn as a
// part reading itself again is, saying nothing and moving no focus, and each starts its life again
// (data-mh-good-for); a newer ask for the same parts drops the answer to an older one, and so does a
// press that redrew one of them while the ask was out.
//
// A form marked data-mh-idle-send, in seconds, is sent by itself, as a press on its button would send
// it, once the page has had nothing typed, pressed, touched or changed for that long, by the browser's
// own elapsed time: a page left at a door goes back by itself, and nothing typed on it stays. The wait
// does not run while the page is hidden (a file open in the device's own viewer), and starts again from
// the beginning when the page is shown. Where the form is also marked data-mh-idle-hidden, in seconds,
// it is sent once the page has been hidden that long in one stretch: at that moment where the browser
// still runs a hidden page's timers, and otherwise as soon as the page is shown again. Where the form
// also names data-mh-idle-hidden-mark, an address of the frontend's own, a POST with the form's own
// _token and nothing else is sent there once each time the page becomes hidden, so the server knows
// the page is away and not idle. It keeps nothing and talks to no address but the frontend's own.
//
// A field marked data-mh-send-on-change sends its form once its value is changed, as a press on the
// form's button would, so a choice saves with no button of its own: in place where the form names its
// parts, and as an ordinary form where this browser cannot. The form is the field's own, named by the
// field's form attribute where it stands outside it. Its focus is put back on the field as drawn again,
// found by its id. With script off the form's own button sends it.
'use strict';

(() => {
    document.addEventListener('change', (event) => {
        const field = event.target;
        const form = (field instanceof HTMLSelectElement || field instanceof HTMLInputElement) && field.hasAttribute('data-mh-send-on-change') ? field.form : null;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    });

    if (typeof fetch !== 'function' || typeof DOMParser !== 'function' || typeof AbortController !== 'function') {
        return;
    }

    /** The header a form is sent with, which names the parts its answer redraws. */
    const TARGET_HEADER = 'MH-Target';

    /** The header a part's own read of this page is sent with, which the frontend answers without using up what was flashed. */
    const READ_HEADER = 'MH-Read-Again';

    /** The header of the frontend's answer to a part's own read that can no longer read. */
    const STOPPED_HEADER = 'MH-Read-Stopped';

    /** The header of a 204 that says where the browser goes next. */
    const GO_HEADER = 'MH-Go';

    /** The milliseconds a request waits for its answer. */
    const WAIT_MS = 15000;

    /** The milliseconds a notice of success stays, while nobody holds it. */
    const NOTICE_MS = 6000;

    /** What a notice says when an answer did not arrive. */
    const LOST = 'The answer did not arrive, so it may have gone through. Look before you send it again.';

    /** What a notice says when an answer came back that this script cannot draw from and says no words. */
    const FAILED = 'That did not work. Look before you send it again.';

    /** What a notice says when the session's token ran out (the answer 419). */
    const SESSION_ENDED = 'Your session ran out. Reload the page and try again.';

    /** What a notice says when an answer holds not every part it was to redraw. */
    const PART_MISSING = 'Part of this page could not be drawn again. Reload the page to see all of it.';

    /** What a notice says when the parts stopped reading themselves again, since the person has been away. */
    const AWAY = 'This page stopped updating because you have been away. Reload the page to go on.';

    /** What is never taken into the page from an answer, since it would run, load or lead elsewhere. */
    const UNSAFE = 'script, meta, base, object, embed, iframe[srcdoc]';

    /** The class an element marked data-mh-heartbeat is given when a redraw shows its thing seen again. */
    const BEAT = 'mh-heartbeat--beat';

    /** How many times a wait for one thing to settle (data-mh-read-again-for) is read again by itself. */
    const MOST_READS = 20;

    /** The longest a part that reads itself again waits between two reads, in seconds, while its reads fail. */
    const SLOWEST_SECONDS = 300;

    /** The start of the key a wait's count of reads is kept under in the tab's session storage, with the thing after it. */
    const READS_KEY = 'mhReadAgain:';

    /** The id of the region a strip of tabs switches, which a page that draws tabs marks (<x-tab-panel>). */
    const TAB_PANEL = 'tabPanel';

    /** The id of the strip of tabs (<x-tabs>). */
    const TAB_STRIP = 'tabStrip';

    /** The id of a tab's page's header, where it differs between the tabs of its strip. */
    const TAB_HEAD = 'tabHead';

    /** The field of a form that carries its idempotency key (App\Support\Admin\IdempotencyKeys::FIELD). */
    const KEY_FIELD = 'idempotencyKey';

    /** What marks a button whose press only shows something and writes nothing (<x-button shows-only>). */
    const SHOWS_ONLY = 'data-mh-shows-only';

    /** What makes a form a page of its own, which this script never sends. */
    const PAGE_FORM = '[data-mh-page], [data-mh-shown-once], [data-mh-sign-out], [data-mh-passkey]';

    /** The one place of the shell for notices; null where the page draws none. */
    const notices = document.querySelector('[data-mh-notices]');

    /** The presses waiting or under way, one after another. */
    let queue = Promise.resolve();

    /** How many presses and reads of a list are waiting or under way. */
    let queued = 0;

    /** What the presses under way will redraw once the last is answered; null while none is. */
    let round = null;

    /** How many times a press or a list redrew each part, by its id, so a read begun before is not drawn over it. */
    const pressed = new Map();

    /** The parts the history entry shown now redraws, which Back redraws too as it leaves it. */
    let shownIds = window.history.state && Array.isArray(window.history.state.mhParts) ? window.history.state.mhParts : [];

    /** The fields a person types or chooses in, whose focus holds a read of the part they stand in. */
    const FIELDS = 'input:not([type="button"]):not([type="submit"]):not([type="reset"]):not([type="image"]):not([type="hidden"]), select, textarea, [contenteditable]:not([contenteditable="false"])';

    /** The address the parts were last drawn from. */
    let drawnAt = window.location.href;

    /** The parts that read themselves again, by id, each with its timer. */
    const watched = new Map();

    /** The timer that ends the life of each part that declares one (data-mh-good-for), by id. */
    const lives = new Map();

    /** How many times a page's own script asked for each set of parts (mh:read with ids), by the ids, so an older answer is dropped. */
    const asks = new Map();

    /** How many reads in a row of each part that reads itself again failed, by id: none for a part whose last read was answered. */
    const failures = new Map();

    /** Whether the parts that are not waits stopped reading themselves again, at an answer MH-Read-Stopped. */
    let stopped = false;

    /** The notice that says AWAY while the page is stopped; null while it is not. */
    let awayNotice = null;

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
     * Whether an address is this page: the same origin and path, whatever the query.
     *
     * @param {string} address The address.
     * @returns {boolean}
     */
    const thisPage = (address) => {
        try {
            const there = new URL(address, window.location.href);
            return there.origin === window.location.origin && there.pathname === window.location.pathname;
        } catch {
            return false;
        }
    };

    /**
     * The ids a target names.
     *
     * @param {string|null} target The value of data-mh-target.
     * @returns {string[]}
     */
    const idsOf = (target) => (target || '').split(/\s+/).filter((id) => id !== '');

    /**
     * The parts of this page that ids name, or null where one is not a part of this page.
     *
     * @param {string[]} ids The ids.
     * @returns {HTMLElement[]|null}
     */
    const partsHere = (ids) => {
        const parts = ids.map((id) => document.getElementById(id));
        return ids.length > 0 && parts.every((part) => part instanceof HTMLElement && part.hasAttribute('data-mh-part')) ? parts : null;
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
     * Where a press sends its form, and how: the pressed button's own address, method and encoding where
     * it names them (formaction, formmethod, formenctype), else the form's.
     *
     * @param {HTMLFormElement} form The form.
     * @param {HTMLElement|null} submitter The button pressed.
     * @returns {{action: string, method: string, enctype: string}}
     */
    const sendingOf = (form, submitter) => {
        const button = submitter instanceof HTMLButtonElement || submitter instanceof HTMLInputElement ? submitter : null;
        return {
            action: button !== null && button.hasAttribute('formaction') ? button.formAction : actionOf(form),
            method: button !== null && button.hasAttribute('formmethod') ? button.formMethod : methodOf(form),
            enctype: button !== null && button.hasAttribute('formenctype') ? button.formEnctype : form.enctype,
        };
    };

    /**
     * Whether this script sends a press of a form: the form names parts of this page, the press goes to
     * the frontend, and the form is not a page of its own.
     *
     * @param {HTMLFormElement} form The form.
     * @param {{action: string, method: string}} sending Where the press goes, and how.
     * @returns {boolean}
     */
    const takes = (form, sending) => (sending.method === 'post' || sending.method === 'get')
        && !form.matches(PAGE_FORM) && form.querySelector('input[type="password"]') === null
        && ownAddress(sending.action) && partsHere(idsOf(form.getAttribute('data-mh-target'))) !== null;

    /**
     * What a form sends, with the button pressed.
     *
     * @param {HTMLFormElement} form The form.
     * @param {HTMLElement|null} submitter The button pressed.
     * @returns {FormData}
     */
    const formData = (form, submitter) => {
        try {
            return new FormData(form, submitter);
        } catch {
            const data = new FormData(form);
            if ((submitter instanceof HTMLButtonElement || submitter instanceof HTMLInputElement) && submitter.name) {
                data.append(submitter.name, submitter.value);
            }
            return data;
        }
    };

    /**
     * Send a form as the browser would without this script, with the pressed button's name and value
     * and to where it sends: used only where this script failed before it sent anything.
     *
     * @param {HTMLFormElement} form The form.
     * @param {HTMLElement|null} submitter The button pressed.
     * @param {{action: string, method: string, enctype: string}} sending Where the press goes, and how.
     */
    const sendPlain = (form, submitter, sending) => {
        form.setAttribute('action', sending.action);
        form.setAttribute('method', sending.method);
        form.enctype = sending.enctype;
        if ((submitter instanceof HTMLButtonElement || submitter instanceof HTMLInputElement) && submitter.name) {
            const carried = document.createElement('input');
            carried.type = 'hidden';
            carried.name = submitter.name;
            carried.value = submitter.value;
            form.append(carried);
        }
        HTMLFormElement.prototype.submit.call(form);
    };

    /**
     * Fetch an address, ended after WAIT_MS, and read the answer as a document where it is a page. The
     * server is always asked, so a page the browser keeps a while (the visitor's home) is never drawn
     * from its kept copy after a press.
     *
     * @param {string} address The address.
     * @param {RequestInit} options How.
     * @returns {Promise<{answer: Response, page: Document|null}|null>} Null where no answer came.
     */
    const fetchPage = async (address, options = {}) => {
        const ending = new AbortController();
        const timer = window.setTimeout(() => ending.abort(), WAIT_MS);
        try {
            const answer = await fetch(address, { cache: 'no-cache', ...options, credentials: 'same-origin', signal: ending.signal });
            const html = (answer.headers.get('Content-Type') || '').includes('text/html');
            return { answer, page: html ? new DOMParser().parseFromString(await answer.text(), 'text/html') : null };
        } catch {
            return null;
        } finally {
            window.clearTimeout(timer);
        }
    };

    /** The controls a person can press or fill, among which the pressed one is found again. */
    const CONTROLS = 'button, a[href], input:not([type="hidden"]), select, textarea, summary';

    /**
     * Where the pressed control stands now: its id, or its nearest ancestor's with one, and its top on
     * the screen, with the control's words, by which it is found again inside that ancestor, and the id
     * of the part it stands in, which takes the focus where it is gone. A control in the modal's dialog
     * stands for what opened the dialog.
     *
     * @param {Element|null} control The control.
     * @returns {{id: string, top: number, words: string, part: string}|null}
     */
    const spotOf = (control) => {
        const dialog = control ? control.closest('dialog[data-mh-modal]') : null;
        const from = dialog ? document.getElementById(dialog.getAttribute('data-mh-opened-from') || '') : null;
        const anchor = from || (control ? control.closest('[id]') : null);
        const words = control && !from && control !== anchor ? control.textContent.trim() : '';
        const part = anchor ? anchor.closest('[data-mh-part][id]') : null;
        return anchor ? { id: anchor.id, top: anchor.getBoundingClientRect().top, words, part: part ? part.id : '' } : null;
    };

    /**
     * Whether an element is shown: it has a box on the screen, so it is not hidden, not in a closed box
     * and not drawn as nothing.
     *
     * @param {Element} element The element.
     * @returns {boolean}
     */
    const shown = (element) => element.getClientRects().length > 0;

    /**
     * Whether a part draws something: a control or some text shown in it.
     *
     * @param {HTMLElement} part The part.
     * @returns {boolean}
     */
    const drawsSomething = (part) => {
        if (Array.from(part.querySelectorAll(CONTROLS)).some(shown)) {
            return true;
        }
        const texts = document.createTreeWalker(part, NodeFilter.SHOW_TEXT);
        for (let text = texts.nextNode(); text !== null; text = texts.nextNode()) {
            if (text.textContent.trim() !== '' && text.parentElement instanceof Element && shown(text.parentElement)) {
                return true;
            }
        }
        return false;
    };

    /**
     * The control to focus inside what the pressed control stood in: the one with its words, or the
     * first, where that is not a part as a whole; or the element itself where it is a control.
     *
     * @param {HTMLElement} found What the pressed control stood in, as redrawn.
     * @param {string} words The pressed control's words.
     * @param {boolean} whole Whether it is a part as a whole, whose first control is not the one pressed.
     * @returns {HTMLElement|null}
     */
    const controlIn = (found, words, whole) => {
        if (found.matches(CONTROLS)) {
            return found;
        }
        const controls = Array.from(found.querySelectorAll(CONTROLS)).filter((control) => control instanceof HTMLElement && !control.matches(':disabled') && shown(control));
        const same = words === '' ? undefined : controls.find((control) => control.textContent.trim() === words);
        return same || (whole ? null : controls[0] || null);
    };

    /**
     * Remove what would run, load or lead elsewhere from a part taken from an answer: the elements of
     * UNSAFE, and every attribute that names a handler or an address of javascript:, read as a browser
     * reads it, with its tabs, line breaks, spaces and control characters left out.
     *
     * @param {Element} part The part, in the parsed answer.
     */
    const clean = (part) => {
        part.querySelectorAll(UNSAFE).forEach((element) => element.remove());
        for (const element of [part, ...part.querySelectorAll('*')]) {
            for (const attribute of Array.from(element.attributes)) {
                if (attribute.name.startsWith('on') || /^javascript:/i.test(attribute.value.replace(/[\u0000-\u0020\u007f]/g, ''))) {
                    element.removeAttribute(attribute.name);
                }
            }
        }
    };

    /**
     * Give a part here the attributes of the same part in the answer, its id aside.
     *
     * @param {HTMLElement} here The part on this page.
     * @param {Element} there The part in the answer.
     */
    const syncAttributes = (here, there) => {
        for (const attribute of Array.from(here.attributes)) {
            if (attribute.name !== 'id' && !there.hasAttribute(attribute.name)) {
                here.removeAttribute(attribute.name);
            }
        }
        for (const attribute of Array.from(there.attributes)) {
            if (attribute.name !== 'id') {
                here.setAttribute(attribute.name, attribute.value);
            }
        }
    };

    /**
     * The moment an element marked data-mh-heartbeat says its thing was last seen, in seconds, or null
     * where it says none.
     *
     * @param {Element} element The element.
     * @returns {number|null}
     */
    const seenAt = (element) => {
        const at = (element.getAttribute('data-mh-heartbeat-at') || '').trim();
        return at !== '' && Number.isFinite(Number(at)) ? Number(at) : null;
    };

    /**
     * The moment each thing a part draws was last seen, as the part was drawn (data-mh-heartbeat, with
     * data-mh-heartbeat-at in seconds), by the thing; null for a thing never seen.
     *
     * @param {Element} part The part.
     * @returns {Map<string, (number|null)>}
     */
    const heartbeatsIn = (part) => new Map(Array.from(part.querySelectorAll('[data-mh-heartbeat]'), (element) => [
        element.getAttribute('data-mh-heartbeat') || '',
        seenAt(element),
    ]));

    /**
     * Whether a thing drawn before has been seen again: it is seen now, and was drawn with no moment or
     * with an earlier one. A thing not drawn before has nothing to be seen again since.
     *
     * @param {boolean} drawnBefore Whether the part drew the thing before.
     * @param {number|null} was The moment it was drawn with before.
     * @param {number|null} now The moment it is drawn with now.
     * @returns {boolean}
     */
    const seenAgain = (drawnBefore, was, now) => drawnBefore && now !== null && (was === null || now > was);

    /**
     * Mark to beat each element of a part just redrawn whose thing has been seen again since the part
     * was drawn before.
     *
     * @param {Element} part The part, redrawn.
     * @param {Map<string, (number|null)>} before The moments the part was drawn with before (heartbeatsIn).
     */
    const beat = (part, before) => {
        part.querySelectorAll('[data-mh-heartbeat]').forEach((element) => {
            const thing = element.getAttribute('data-mh-heartbeat') || '';
            element.classList.toggle(BEAT, seenAgain(before.has(thing), before.get(thing) ?? null, seenAt(element)));
        });
    };

    /**
     * The sentence of one element marked as a notice, with whether it is a refusal: an alert, or of the
     * kit's class for danger.
     *
     * @param {Element} marked The element.
     * @returns {{text: string, error: boolean}}
     */
    const noticeOf = (marked) => ({
        text: (marked.querySelector('.alert-title') || marked).textContent.replace(/\s+/g, ' ').trim(),
        error: marked.matches('[role="alert"], .alert-danger'),
    });

    /**
     * The sentences of a page marked as notices, each with whether it is a refusal.
     *
     * @param {Document} page The page.
     * @returns {{text: string, error: boolean}[]}
     */
    const noticesIn = (page) => Array.from(page.querySelectorAll('[data-mh-notice]')).map((marked) => noticeOf(marked)).filter((notice) => notice.text !== '');

    /**
     * Take a notice away, giving the focus to the page where the notice held it.
     *
     * @param {HTMLElement} notice The notice.
     */
    const dismiss = (notice) => {
        const held = notice.contains(document.activeElement);
        notice.remove();
        const main = document.getElementById('main');
        if (held && main instanceof HTMLElement) {
            main.focus({ preventScroll: true });
        }
    };

    /**
     * Say a sentence in the place for notices, with Close. One success shows at a time: a new one takes
     * the place of the one before. A success leaves after NOTICE_MS unless the pointer or the focus is on
     * it; a refusal is an alert, and stays until it is closed. The focus is never moved to it.
     *
     * @param {{text: string, error: boolean}} notice The sentence.
     */
    const say = (notice) => {
        if (!(notices instanceof HTMLElement)) {
            return;
        }
        if (!notice.error) {
            notices.querySelectorAll(':scope > [data-mh-said="done"]').forEach((before) => dismiss(before));
        }
        const box = document.createElement('div');
        box.className = `alert alert-${notice.error ? 'danger' : 'success'} alert-dismissible mh-notices__notice`;
        box.setAttribute('data-testid', 'notice');
        box.setAttribute('data-mh-said', notice.error ? 'refusal' : 'done');
        if (notice.error) {
            box.setAttribute('role', 'alert');
        }
        const words = document.createElement('div');
        words.textContent = notice.text;
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.setAttribute('aria-label', 'Close');
        close.addEventListener('click', () => dismiss(box));
        box.append(words, close);
        notices.append(box);
        if (notice.error) {
            return;
        }
        const leave = () => window.setTimeout(() => {
            if (box.matches(':hover') || box.contains(document.activeElement)) {
                leave();
            } else if (box.isConnected) {
                dismiss(box);
            }
        }, NOTICE_MS);
        leave();
    };

    /**
     * Say in the place for notices what the page as the server drew it says (<x-notices>, and a refusal
     * marked as a notice), and take each line from the page, so it is said once. A line that holds a way
     * on (a link, a button or a form, such as Sign in again) stays in the page as it is, since a notice
     * holds words alone. The focus stays where it is.
     */
    const sayThePagesNotices = () => {
        if (!(notices instanceof HTMLElement)) {
            return;
        }
        document.querySelectorAll('[data-mh-notice]').forEach((marked) => {
            if (marked.closest('dialog') !== null || marked.querySelector('a[href], button, form, input, select, textarea') !== null) {
                return;
            }
            const notice = noticeOf(marked);
            if (notice.text !== '') {
                say(notice);
            }
            marked.remove();
        });
    };

    /**
     * Give an element the focus without moving the page, letting it take the focus for that moment where
     * it cannot: it is made focusable until the focus leaves it.
     *
     * @param {HTMLElement} element The element.
     */
    const focusOn = (element) => {
        const taker = standIn(element);
        if (!taker.matches('a[href], button, input, select, textarea, summary, [tabindex]')) {
            taker.setAttribute('tabindex', '-1');
            taker.addEventListener('blur', () => taker.removeAttribute('tabindex'), { once: true });
        }
        taker.focus({ preventScroll: true });
    };

    /**
     * What takes the focus for an element: the element itself, or, where it is drawn as its contents
     * (display: contents) and so has no box to hold it, the first element shown inside it.
     *
     * @param {HTMLElement} element The element.
     * @returns {HTMLElement}
     */
    const standIn = (element) => {
        if (shown(element) || window.getComputedStyle(element).display !== 'contents') {
            return element;
        }
        const inside = Array.from(element.querySelectorAll('*')).find((child) => child instanceof HTMLElement && shown(child));
        return inside instanceof HTMLElement ? inside : element;
    };

    /**
     * Give an element the focus, and give it again where the focus is then lost: a modal's dialog still
     * open keeps it from the page until it has closed, and closing it gives the focus back to what opened
     * it, which a redraw may have taken away.
     *
     * @param {HTMLElement} element The element.
     */
    const settle = (element) => {
        focusOn(element);
        const again = () => {
            const active = document.activeElement;
            if (element.isConnected && active !== standIn(element) && (active === null || active === document.body || !active.isConnected)) {
                focusOn(element);
            }
        };
        window.setTimeout(again, 0);
        const dialog = document.querySelector('dialog[data-mh-modal]');
        if (dialog instanceof HTMLDialogElement && dialog.open) {
            document.addEventListener('mh:modal-closed', again, { once: true });
        }
    };

    /**
     * The heading of a part, which holds the focus where the control pressed in it is gone: the first
     * heading shown in it, a heading in a closed box or hidden left out; else the element its
     * aria-labelledby names, or that of the nearest element around it with one, where it is shown; else
     * the part itself.
     *
     * @param {HTMLElement} part The part.
     * @returns {HTMLElement}
     */
    const headingOf = (part) => {
        const inside = Array.from(part.querySelectorAll('h1, h2, h3, h4, h5, h6')).find(shown);
        if (inside instanceof HTMLElement) {
            return inside;
        }
        const labelled = part.closest('[aria-labelledby]');
        const named = labelled ? document.getElementById((labelled.getAttribute('aria-labelledby') || '').trim().split(/\s+/)[0]) : null;
        return named instanceof HTMLElement && shown(named) ? named : part;
    };

    /**
     * The ids of the elements marked data-mh-reveal on the page now.
     *
     * @returns {Set<string>}
     */
    const revealedNow = () => new Set(Array.from(document.querySelectorAll('[data-mh-reveal][id]')).map((element) => element.id));

    /**
     * After a redraw: a part newly marked data-mh-reveal is scrolled to, its top below the page's fixed
     * header by the margin the style sheet gives it, and focused; otherwise the pressed
     * control, or its row, is put back where it stood on the screen and focused; where it is gone, the
     * part that held it is focused by its heading, or, where that part was not redrawn or draws nothing,
     * the first part redrawn that draws something. Where no control was pressed (Back), the focus is
     * moved only where it was lost.
     *
     * @param {HTMLElement[]} parts The parts redrawn.
     * @param {{id: string, top: number, words: string, part: string}|null} spot Where the pressed control stood.
     * @param {Set<string>} before The ids marked data-mh-reveal before the redraw.
     */
    const placeFocus = (parts, spot, before) => {
        const revealed = parts.flatMap((part) => [part, ...part.querySelectorAll('[data-mh-reveal]')])
            .find((element) => element instanceof HTMLElement && element.hasAttribute('data-mh-reveal') && !before.has(element.id));
        if (revealed instanceof HTMLElement) {
            revealed.scrollIntoView({ block: 'start' });
            settle(revealed);
            return;
        }
        const found = spot ? document.getElementById(spot.id) : null;
        if (found instanceof HTMLElement) {
            window.scrollBy(0, found.getBoundingClientRect().top - spot.top);
            const control = controlIn(found, spot.words, parts.includes(found));
            if (control !== null) {
                settle(control);
                return;
            }
        }
        const active = document.activeElement;
        if (spot !== null || active === null || active === document.body || !active.isConnected || parts.some((part) => part.contains(active))) {
            const held = spot !== null ? parts.find((part) => part.id === spot.part) : undefined;
            const holder = held !== undefined && drawsSomething(held) ? held : parts.find(drawsSomething);
            const main = document.getElementById('main');
            settle(holder !== undefined ? headingOf(holder) : (main instanceof HTMLElement ? main : parts[0]));
        }
    };

    /**
     * Take named parts from a page into this one, in place: each part that is on both. A part the page
     * does not hold is left as it is, and, but for a part reading itself again, a notice says to reload
     * the page; what the page says is said either way, so nothing fetched is lost.
     *
     * @param {Document} page The page.
     * @param {string[]} ids The parts.
     * @param {{spot: ({id: string, top: number, words: string, part: string}|null), quiet: boolean}} how Where the pressed control
     *     stood, and whether this is a part reading itself again, which says nothing and moves no focus.
     * @returns {boolean} Whether every part was drawn.
     */
    const apply = (page, ids, how) => {
        const pairs = ids.map((id) => [document.getElementById(id), page.getElementById(id)])
            .filter(([here, there]) => here instanceof HTMLElement && here.hasAttribute('data-mh-part') && there !== null);
        const parts = pairs.map(([here]) => here);
        const before = revealedNow();
        if (!how.quiet) {
            document.dispatchEvent(new CustomEvent('mh:page-read', { detail: { page, ids: parts.map((part) => part.id) } }));
        }
        pairs.forEach(([here, there]) => {
            clean(there);
            there.querySelectorAll('[data-mh-notice]').forEach((notice) => notice.remove());
            const wasWait = here.hasAttribute('data-mh-read-again-for');
            syncAttributes(here, there);
            if (wasWait || here.hasAttribute('data-mh-read-again-for')) {
                here.setAttribute('aria-live', 'polite');
            }
            const seen = heartbeatsIn(here);
            here.replaceChildren(...Array.from(there.childNodes).map((node) => document.adoptNode(node)));
            beat(here, seen);
            if (!how.quiet) {
                pressed.set(here.id, (pressed.get(here.id) || 0) + 1);
            }
        });
        parts.forEach(keepGood);
        const whole = parts.length === ids.length;
        if (!how.quiet) {
            stopped = false;
            if (awayNotice !== null) {
                dismiss(awayNotice);
                awayNotice = null;
            }
            noticesIn(page).forEach(say);
            if (!whole) {
                say({ text: PART_MISSING, error: true });
            }
            if (parts.length > 0) {
                placeFocus(parts, how.spot, before);
            }
        }
        watchAgain();
        document.dispatchEvent(new CustomEvent('mh:parts', { detail: { ids: parts.map((part) => part.id) } }));
        return whole;
    };

    /**
     * Mark parts as busy, or not.
     *
     * @param {string[]} ids The parts.
     * @param {boolean} busy Whether they are.
     */
    const markBusy = (ids, busy) => {
        for (const part of partsHere(ids) || []) {
            if (busy) {
                part.setAttribute('aria-busy', 'true');
            } else {
                part.removeAttribute('aria-busy');
            }
        }
    };

    /**
     * Leave this page for another, from the dialog where the press was made in it.
     *
     * @param {string} address Where to go.
     * @param {boolean} inDialog Whether the press was made in the modal's dialog.
     */
    const leave = (address, inDialog) => {
        if (inDialog) {
            document.dispatchEvent(new CustomEvent('mh:modal-go', { detail: { address } }));
        } else {
            window.location.assign(address);
        }
    };

    /**
     * Begin a press, or add it to the presses under way: its parts and its button are marked busy.
     *
     * @param {string[]} ids The parts it redraws.
     * @param {Element|null} control The control pressed.
     * @returns {object} The round of presses it belongs to.
     */
    const begin = (ids, control) => {
        if (round === null) {
            round = { ids: new Set(), count: 0, spot: spotOf(control), inDialog: false, last: null, lost: false, go: null, failed: null, said: [], forms: new Set(), wrote: new Set(), buttons: new Set(), tooLarge: [] };
        }
        ids.forEach((id) => round.ids.add(id));
        markBusy(ids, true);
        if (control instanceof HTMLButtonElement || control instanceof HTMLInputElement) {
            control.classList.add('btn-loading');
            round.buttons.add(control);
        }
        if (control && control.closest('dialog[data-mh-modal]')) {
            round.inDialog = true;
        }
        round.count += 1;
        queued += 1;
        return round;
    };

    /**
     * Keep what a press answered as the one to draw from, keeping the notices of the one before it.
     *
     * @param {object} current The round.
     * @param {{page: (Document|null), address: string}} last The answer.
     */
    const keepLast = (current, last) => {
        if (current.last !== null && current.last.page !== null) {
            current.said.push(...noticesIn(current.last.page).filter((notice) => notice.error));
        }
        current.last = last;
    };

    /**
     * What a notice says for an answer this script cannot draw from: the session's end for a 419, else
     * the answer's own words, the heading of its alert or its title, else FAILED.
     *
     * @param {Response} answer The answer.
     * @param {Document|null} page The answer as a document, where it is a page.
     * @returns {string}
     */
    const failureOf = (answer, page) => {
        if (answer.status === 419) {
            return SESSION_ENDED;
        }
        const alert = page !== null ? page.querySelector('[role="alert"]') : null;
        const words = alert !== null ? (alert.querySelector('.alert-title, h1, h2, h3, h4') || alert).textContent : (page !== null ? page.title.split(' · ')[0] : '');
        return words.replace(/\s+/g, ' ').trim() || FAILED;
    };

    /**
     * Send one press and keep what its answer asks for in its round. Whatever comes back, the press is
     * never sent again.
     *
     * @param {object} current The round.
     * @param {FormData} data What it sends.
     * @param {{action: string, enctype: string}} sending Where it goes, and how it is encoded.
     * @param {string[]} ids The parts it redraws.
     * @param {HTMLFormElement} form The form pressed.
     */
    const sendOne = async (current, data, sending, ids, form) => {
        const multipart = sending.enctype === 'multipart/form-data';
        const sent = await fetchPage(sending.action, {
            method: 'POST',
            headers: { [TARGET_HEADER]: ids.join(' '), Accept: 'text/html' },
            body: multipart ? data : new URLSearchParams(data),
        });
        if (sent === null) {
            current.lost = true;
            return;
        }
        const { answer, page } = sent;
        if (answer.status === 413) {
            current.tooLarge.push(form);
            return;
        }
        const goTo = answer.headers.get(GO_HEADER);
        if (answer.status === 204 && goTo) {
            if (thisPage(goTo)) {
                keepLast(current, { page: null, address: goTo });
            } else {
                current.go = goTo;
            }
        } else if (page !== null && answer.ok && thisPage(answer.url || sending.action)) {
            keepLast(current, { page, address: answer.url });
        } else if (page !== null && answer.ok && answer.redirected) {
            current.go = answer.url;
        } else {
            current.failed = failureOf(answer, page);
        }
    };

    /**
     * Say beside a file field that its file did not arrive, as the kit draws a field's refusal: the field
     * marked invalid, and the sentence under it, in the element its id names for its error where the page
     * drew one, else in one made with text alone after the field and its hints.
     *
     * @param {HTMLInputElement} field The file field.
     * @param {string} words The sentence.
     */
    const refuseField = (field, words) => {
        field.classList.add('is-invalid');
        field.setAttribute('aria-invalid', 'true');
        const id = field.id ? `${field.id}-error` : '';
        let note = id !== '' ? document.getElementById(id) : null;
        if (note === null) {
            note = document.createElement('div');
            note.className = 'invalid-feedback';
            if (id !== '') {
                note.id = id;
                field.setAttribute('aria-describedby', `${field.getAttribute('aria-describedby') || ''} ${id}`.trim());
            }
            let after = field;
            while (after.nextElementSibling !== null && after.nextElementSibling.classList.contains('form-hint')) {
                after = after.nextElementSibling;
            }
            after.after(note);
        }
        note.textContent = words;
    };

    /**
     * Say that the file of a form the web server refused as too large did not arrive: beside each of its
     * file fields that holds a file (or each of them, where none still does), found again by its id where
     * the form was drawn again; in a notice that stays where the form is not in the modal's dialog; and
     * make the form ready to send again, since nothing behind the web server saw it.
     *
     * @param {HTMLFormElement} form The form.
     */
    const notArrived = (form) => {
        const words = (form.getAttribute('data-mh-file-not-arrived') || '').trim() || FAILED;
        const fields = Array.from(form.querySelectorAll('input[type="file"][name]'))
            .map((field) => (field.isConnected || field.id === '' ? field : document.getElementById(field.id)))
            .filter((field) => field instanceof HTMLInputElement && field.isConnected);
        const holding = fields.filter((field) => field.files !== null && field.files.length > 0);
        (holding.length > 0 ? holding : fields).forEach((field) => refuseField(field, words));
        if (form.closest('dialog[data-mh-modal]') === null) {
            say({ text: words, error: true });
        }
        const ready = form.isConnected ? form : (form.id !== '' ? document.getElementById(form.id) : null);
        if (ready instanceof HTMLFormElement) {
            ready.dispatchEvent(new CustomEvent('mh:release', { bubbles: true }));
        }
    };

    /**
     * Free what the round held: its buttons, its parts and the forms it sent that are still on the
     * page. A form whose idempotency key went out and that its answer did not draw again stays switched
     * off, so its key is never sent for a second press. A form that only presses that show something sent
     * in the round sent no key, and is free again.
     *
     * @param {object} current The round.
     */
    const release = (current) => {
        current.buttons.forEach((button) => button.classList.remove('btn-loading'));
        markBusy(Array.from(current.ids), false);
        for (const form of current.forms) {
            if (form.isConnected && (form.querySelector(`input[name="${KEY_FIELD}"]`) === null || !current.wrote.has(form))) {
                form.dispatchEvent(new CustomEvent('mh:release', { bubbles: true }));
            }
        }
    };

    /**
     * A promise kept once the modal's dialog has closed and given the focus back
     * (public/assets/modal.js fires mh:modal-closed), or at once where it is not open; at the latest
     * after WAIT_MS.
     *
     * @returns {Promise<void>}
     */
    const modalClosed = () => new Promise((resolve) => {
        const dialog = document.querySelector('dialog[data-mh-modal]');
        if (!(dialog instanceof HTMLDialogElement) || !dialog.open) {
            resolve();
            return;
        }
        const timer = window.setTimeout(resolve, WAIT_MS);
        document.addEventListener('mh:modal-closed', () => {
            window.clearTimeout(timer);
            resolve();
        }, { once: true });
    });

    /**
     * Once the last press of a round is answered, draw the parts from the last answer and say what was
     * done; or, where the answer did not arrive or could not be drawn from, say so and read the parts
     * again; or go where the answer leads.
     *
     * @param {object} current The round.
     */
    const finish = async (current) => {
        const ids = Array.from(current.ids);
        if (current.go !== null) {
            leave(current.go, current.inDialog);
            return;
        }
        let closed = Promise.resolve();
        if (current.inDialog) {
            closed = modalClosed();
            document.dispatchEvent(new CustomEvent('mh:modal-close'));
        }
        current.said.forEach(say);
        let last = current.last;
        const again = current.lost || current.failed !== null;
        if (again) {
            say({ text: current.lost ? LOST : current.failed, error: true });
            last = { page: null, address: window.location.href };
        }
        if (last === null) {
            release(current);
            return;
        }
        let page = last.page;
        let address = last.address;
        if (page === null) {
            const read = await fetchPage(address, { headers: { Accept: 'text/html', [TARGET_HEADER]: ids.join(' ') } });
            if (read === null || read.page === null || !read.answer.ok) {
                if (again) {
                    release(current);
                } else {
                    leave(address, false);
                }
                return;
            }
            page = read.page;
            address = read.answer.url || address;
        }
        if (page.querySelector('dialog[data-mh-confirm]') !== null || !thisPage(address)) {
            leave(address, false);
            return;
        }
        for (const box of page.querySelectorAll('details[data-mh-confirm-action-opens] form:not([data-mh-target])')) {
            box.setAttribute('data-mh-target', ids.join(' '));
        }
        await closed;
        apply(page, ids, { spot: current.spot, quiet: false });
        release(current);
    };

    /**
     * Run a job after the presses before it, and finish the round once its last job is done. An error
     * of this script's own opens the page whole.
     *
     * @param {object} current The round the job belongs to.
     * @param {function(): Promise<void>} job The job.
     */
    const enqueue = (current, job) => {
        queue = queue.then(async () => {
            try {
                await job();
            } catch {
                current.go = current.go || window.location.href;
            }
            current.count -= 1;
            if (current.count === 0) {
                if (round === current) {
                    round = null;
                }
                try {
                    await finish(current);
                    current.tooLarge.forEach(notArrived);
                } catch {
                    window.location.assign(window.location.href);
                }
            }
            queued -= 1;
        });
    };

    /**
     * Take a press of a POST form with a target: the parts the pressed button names in its own
     * data-mh-target where it names some (a document's Preview, which redraws its card alone), else the
     * form's. A press of a button marked SHOWS_ONLY is sent without the form's idempotency key; any other
     * press writes, and its form is held as one whose key went out.
     *
     * @param {HTMLFormElement} form The form.
     * @param {FormData} data What it sends, read as it was pressed.
     * @param {HTMLElement|null} submitter The button pressed.
     * @param {{action: string, enctype: string}} sending Where it goes, and how it is encoded.
     */
    const press = (form, data, submitter, sending) => {
        const own = submitter !== null ? submitter.getAttribute('data-mh-target') : null;
        const ids = idsOf(own !== null && own !== '' ? own : form.getAttribute('data-mh-target'));
        const showsOnly = submitter !== null && submitter.hasAttribute(SHOWS_ONLY);
        if (showsOnly) {
            data.delete(KEY_FIELD);
        }
        const current = begin(ids, submitter || document.activeElement);
        current.forms.add(form);
        if (!showsOnly) {
            current.wrote.add(form);
        }
        enqueue(current, () => sendOne(current, data, sending, ids, form));
    };

    /**
     * Redraw parts from an address another script names (a modal saved over this page).
     *
     * @param {string} address The page to draw from.
     * @param {string[]} ids The parts.
     * @param {Element|null} control What opened the modal.
     */
    const redrawFrom = (address, ids, control) => {
        if (partsHere(ids) === null || !thisPage(address)) {
            window.location.assign(address);
            return;
        }
        const current = begin(ids, control);
        enqueue(current, async () => keepLast(current, { page: null, address }));
    };

    /**
     * Read a list's address and redraw its parts from it, adding the address to the history; or, for
     * Back, redraw them from the address the history came back to.
     *
     * @param {string} address The address.
     * @param {string[]} ids The parts.
     * @param {Element|null} control The control pressed.
     * @param {boolean} push Whether the address is added to the history.
     * @param {string|null} declaredBy The id of the form whose element in the answer says the address the
     *     list stands at (data-mh-address), which is added in place of the address read; null for none.
     * @param {boolean} tab Whether this is a tab's page, which may be another address of the frontend.
     */
    const browse = (address, ids, control, push, declaredBy = null, tab = false) => {
        queued += 1;
        markBusy(ids, true);
        const spot = spotOf(control);
        const button = control instanceof HTMLButtonElement ? control : null;
        if (button !== null) {
            button.classList.add('btn-loading');
        }
        queue = queue.then(async () => {
            try {
                const read = await fetchPage(address, { headers: { Accept: 'text/html', [TARGET_HEADER]: ids.join(' ') } });
                const drawable = read !== null && read.page !== null && read.answer.ok && read.page.querySelector('dialog[data-mh-confirm]') === null
                    && (tab || !thisPage(address) ? sameStrip(read, address, ids) : thisPage(read.answer.url || address));
                const declared = drawable ? declaredAddress(read.page, declaredBy) : null;
                if (drawable) {
                    apply(read.page, ids, { spot, quiet: false });
                    if (read.page.title.trim() !== '') {
                        document.title = read.page.title;
                    }
                    if (tab) {
                        tabShown(spot === null);
                    }
                }
                if (!drawable) {
                    window.location.assign(read !== null && read.answer.redirected ? read.answer.url : address);
                } else if (push) {
                    if (!(window.history.state && window.history.state.mhParts)) {
                        window.history.replaceState({ ...(window.history.state || {}), mhParts: ids }, '', window.location.href);
                    }
                    window.history.pushState({ mhParts: ids }, '', declared || read.answer.url || address);
                    shownIds = ids;
                }
                drawnAt = window.location.href;
            } catch {
                window.location.assign(address);
            } finally {
                markBusy(ids, false);
                if (button !== null) {
                    button.classList.remove('btn-loading');
                }
                queued -= 1;
            }
        });
    };

    /**
     * The address the list stands at as the answer says it: the attribute data-mh-address of the element
     * with the given id, where it is this page; null where there is none.
     *
     * @param {Document} page The answer.
     * @param {string|null} id The id of the element that says it.
     * @returns {string|null}
     */
    const declaredAddress = (page, id) => {
        const element = id ? page.getElementById(id) : null;
        const address = element ? element.getAttribute('data-mh-address') : null;
        return address && thisPage(address) ? new URL(address, window.location.href).href : null;
    };

    /**
     * The paths of the scripts a page loads.
     *
     * @param {Document} page The page.
     * @returns {Set<string>}
     */
    const scriptsOf = (page) => new Set(Array.from(page.querySelectorAll('script[src]')).map((script) => {
        try {
            return new URL(script.getAttribute('src') || '', window.location.href).pathname;
        } catch {
            return '';
        }
    }));

    /**
     * Whether a tab's page is a page of the same strip as this one, whose parts can be drawn here (and so
     * whether a link's page at another address is this page there, as a roster at another meeting): it is
     * the frontend's own and was not reached by a redirect, is drawn in the same layout (the mark
     * data-mh-layout on <body>, which the server draws and no script changes), holds the header (tabHead)
     * exactly where this page does, holds every part the tab redraws, and loads no script this page did not.
     *
     * @param {{answer: Response, page: Document}} read The tab's page, as it was read.
     * @param {string} address Where it was asked for.
     * @param {string[]} ids The parts the tab redraws.
     * @returns {boolean}
     */
    const sameStrip = (read, address, ids) => {
        const page = read.page;
        const here = scriptsOf(document);
        const layout = (body) => (body !== null ? body.getAttribute('data-mh-layout') : null);
        return ownAddress(read.answer.url || address) && !read.answer.redirected
            && layout(document.body) !== null && layout(page.body) === layout(document.body)
            && (page.getElementById(TAB_HEAD) !== null) === (document.getElementById(TAB_HEAD) !== null)
            && ids.every((id) => {
                const there = page.getElementById(id);
                return there !== null && there.hasAttribute('data-mh-part');
            })
            && Array.from(scriptsOf(page)).every((path) => here.has(path));
    };

    /**
     * After a tab's page is drawn: after Back or Forward, the tab shown takes the focus where the focus
     * was in the strip or was lost; and where the strip's top is above the screen or under the page's
     * fixed header, the strip is scrolled into view.
     *
     * @param {boolean} fromHistory Whether Back or Forward drew it, so no tab was pressed.
     */
    const tabShown = (fromHistory) => {
        const strip = document.getElementById(TAB_STRIP);
        if (!(strip instanceof HTMLElement)) {
            return;
        }
        const active = document.activeElement;
        const shownTab = strip.querySelector('a[aria-current="page"]');
        if (fromHistory && shownTab instanceof HTMLElement && (active === null || active === document.body || !active.isConnected || strip.contains(active))) {
            focusOn(shownTab);
        }
        const header = document.querySelector('.mh-header');
        const below = header instanceof HTMLElement ? header.getBoundingClientRect().bottom : 0;
        if (strip.getBoundingClientRect().top < below) {
            strip.scrollIntoView({ block: 'start' });
        }
    };

    /**
     * The address a GET form sends to, with what it holds now.
     *
     * @param {HTMLFormElement} form The form.
     * @param {HTMLElement|null} submitter The button pressed.
     * @returns {string}
     */
    const addressOf = (form, submitter) => {
        const address = new URL(sendingOf(form, submitter).action, window.location.href);
        address.search = new URLSearchParams(formData(form, submitter)).toString();
        return address.toString();
    };

    /**
     * The parts of this page that ids name, those that are not here left out.
     *
     * @param {string[]} ids The ids.
     * @returns {HTMLElement[]}
     */
    const partsOf = (ids) => ids.map((id) => document.getElementById(id))
        .filter((part) => part instanceof HTMLElement && part.hasAttribute('data-mh-part'));

    /**
     * The ids a part that reads itself again redraws: its own, then those it names in data-mh-target.
     *
     * @param {HTMLElement} part The part.
     * @returns {string[]}
     */
    const readsWith = (part) => [part.id, ...idsOf(part.getAttribute('data-mh-target')).filter((id) => id !== part.id)];

    /**
     * Whether a read must wait: the tab is hidden, a dialog or a box is open, the focus is in a field of
     * one of the parts it would redraw, or a press works.
     *
     * @param {HTMLElement[]} parts The parts it would redraw.
     * @returns {boolean}
     */
    const waiting = (parts) => {
        const active = document.activeElement;
        return document.hidden || queued > 0 || document.querySelector('dialog[open]') !== null
            || parts.some((part) => part.querySelector('details[open]') !== null)
            || (active instanceof Element && active.matches(FIELDS) && parts.some((part) => part.contains(active)));
    };

    /**
     * Whether an answer still draws a part as a wait for something to settle.
     *
     * @param {Element|null} there The part in the answer.
     * @returns {boolean}
     */
    const stillWaits = (there) => there !== null && there.hasAttribute('data-mh-read-again') && there.hasAttribute('data-mh-read-again-for');

    /**
     * The words of a part, its spaces made one, by which a wait's answer that says the same is known.
     *
     * @param {Element|null} part The part, on this page or in an answer.
     * @returns {string}
     */
    const wordsOf = (part) => (part === null ? '' : part.textContent.replace(/\s+/g, ' ').trim());

    /**
     * Draw the parts a read redraws from its answer, and put the focus back on the control that held it,
     * by its id, or else, where it is gone, disabled or hidden, on the part it stood in.
     *
     * @param {Document} page The answer.
     * @param {string[]} ids The parts.
     */
    const drawRead = (page, ids) => {
        const active = document.activeElement;
        const holder = active instanceof HTMLElement ? partsOf(ids).find((part) => part !== active && part.contains(active)) : undefined;
        const id = active instanceof HTMLElement ? active.id : '';
        apply(page, ids, { spot: null, quiet: true });
        if (holder instanceof HTMLElement) {
            const again = id !== '' ? document.getElementById(id) : null;
            const usable = again instanceof HTMLElement && holder.contains(again) && !again.matches(':disabled') && shown(again);
            const target = usable ? again : holder;
            if (document.activeElement !== target) {
                focusOn(target);
            }
        }
    };

    /**
     * Whether a part may be read again once more, counting the read where it is a wait for one thing to
     * settle (data-mh-read-again-for): at most MOST_READS reads for that thing in the tab's session, and
     * none where the storage is refused, so its link is left to be pressed by hand.
     *
     * @param {HTMLElement} part The part.
     * @returns {boolean}
     */
    const mayRead = (part) => {
        const wait = part.getAttribute('data-mh-read-again-for');
        if (wait === null) {
            return true;
        }
        try {
            const key = READS_KEY + wait;
            const count = Number(window.sessionStorage.getItem(key) || '0');
            if (!(count < MOST_READS)) {
                return false;
            }
            window.sessionStorage.setItem(key, String(count + 1));
            return true;
        } catch {
            return false;
        }
    };

    /**
     * Read a part again from this page's address, and plan the next read. A read that fails (no answer,
     * an error status, an answer that is not this page) is planned again, slower ({@link plan}), and for
     * a wait loads the page whole; the redirect of a wait's read is not followed, so the page loaded
     * whole is led where its answer leads. Any other read redirected to another page of the frontend goes
     * there, and one redirected elsewhere is a read that failed. An
     * answer of this page without the part, or with the dialog that confirms it is you, stops its reads,
     * and for a wait loads the page whole. A wait's answer that
     * no longer draws the wait is drawn at once; one that still draws it is drawn only where nothing
     * holds the read and the words of some part it redraws differ from that part's here, and is
     * otherwise dropped, since it carries nothing that can be lost. An answer MH-Read-Stopped is checked
     * first: a wait loads the page whole, and any other part stops the reads of the page.
     *
     * @param {string} id The part.
     */
    const readPart = async (id) => {
        const part = document.getElementById(id);
        if (!(part instanceof HTMLElement) || !part.hasAttribute('data-mh-read-again')) {
            watched.delete(id);
            return;
        }
        const ids = readsWith(part);
        if (!waiting(partsOf(ids))) {
            if (!mayRead(part)) {
                watched.delete(id);
                return;
            }
            const wait = part.hasAttribute('data-mh-read-again-for');
            const begun = ids.map((one) => pressed.get(one) || 0);
            const at = window.location.href;
            const read = await fetchPage(at, { headers: { Accept: 'text/html', [READ_HEADER]: ids.join(' ') }, redirect: wait ? 'manual' : 'follow' });
            if (window.location.href !== at) {
                plan(id);
                return;
            }
            if (read !== null && read.answer.headers.get(STOPPED_HEADER) === '1') {
                watched.delete(id);
                if (wait) {
                    window.location.assign(window.location.href);
                } else {
                    stopReads();
                }
                return;
            }
            if (read !== null && wait && (read.page === null || !read.answer.ok || !thisPage(read.answer.url || window.location.href))) {
                watched.delete(id);
                window.location.assign(window.location.href);
                return;
            }
            if (read !== null && read.answer.ok && read.answer.redirected && !thisPage(read.answer.url) && ownAddress(read.answer.url)) {
                watched.delete(id);
                window.location.assign(read.answer.url);
                return;
            }
            if (read === null || read.page === null || !read.answer.ok || !thisPage(read.answer.url || window.location.href)) {
                plan(id, true);
                return;
            }
            if (read.page.getElementById(id) === null || read.page.querySelector('dialog[data-mh-confirm]') !== null) {
                watched.delete(id);
                if (wait) {
                    window.location.assign(window.location.href);
                }
                return;
            }
            const there = read.page.getElementById(id);
            const fresh = ids.every((one, at) => (pressed.get(one) || 0) === begun[at]);
            if (wait && !stillWaits(there)) {
                drawRead(read.page, ids);
            } else if (fresh && !waiting(partsOf(ids)) && !(wait && ids.every((one) => wordsOf(read.page.getElementById(one)) === wordsOf(document.getElementById(one))))) {
                drawRead(read.page, ids);
            }
            ids.forEach((one) => {
                if (read.page.getElementById(one) !== null) {
                    keepGood(document.getElementById(one));
                }
            });
            plan(id, false);
            return;
        }
        plan(id);
    };

    /**
     * Stop every part of the page that reads itself again and is not a wait, and say why once, in a
     * notice that stays. A wait goes on, and loads the page whole when it meets the stop.
     */
    const stopReads = () => {
        if (stopped) {
            return;
        }
        stopped = true;
        for (const [id, timer] of [...watched]) {
            const part = document.getElementById(id);
            if (!(part instanceof HTMLElement && part.hasAttribute('data-mh-read-again-for'))) {
                window.clearTimeout(timer);
                watched.delete(id);
            }
        }
        say({ text: AWAY, error: true });
        awayNotice = notices instanceof HTMLElement ? notices.lastElementChild : null;
    };

    /**
     * Plan the next read of a part that reads itself again, after the seconds it names; none for a part
     * that is not a wait while the page is stopped. After a read that failed the wait doubles with each
     * failure in a row, to no longer than SLOWEST_SECONDS, and the first read answered brings it back to
     * the part's own seconds.
     *
     * @param {string} id The part.
     * @param {boolean|null} [failed] Whether the read just made failed; null where no read was made, which keeps the count.
     */
    const plan = (id, failed = null) => {
        const part = document.getElementById(id);
        const seconds = part ? Number(part.getAttribute('data-mh-read-again')) : 0;
        if (!(seconds > 0) || (stopped && !part.hasAttribute('data-mh-read-again-for'))) {
            window.clearTimeout(watched.get(id));
            watched.delete(id);
            failures.delete(id);
            return;
        }
        const count = failed === true ? (failures.get(id) || 0) + 1 : (failed === false ? 0 : (failures.get(id) || 0));
        if (count > 0) {
            failures.set(id, count);
        } else {
            failures.delete(id);
        }
        const after = count === 0 ? seconds : Math.max(seconds, Math.min(seconds * 2 ** count, SLOWEST_SECONDS));
        window.clearTimeout(watched.get(id));
        watched.set(id, window.setTimeout(() => readPart(id), after * 1000));
    };

    /**
     * Start, or start again, the life of a part that declares how long what it shows stays good without
     * a read answered (data-mh-good-for, in seconds): once that long has passed by the browser's own
     * elapsed time (performance.now(), never the wall clock), the part is drawn with its own words for
     * that, from the template beside it that names it (template[data-mh-stale-for]). The page's load
     * starts it, and every drawing of the part and every read answered that holds it starts it again. A
     * part that declares none, or has no such template, is left as it is.
     *
     * @param {Element|null} part The part.
     */
    const keepGood = (part) => {
        if (!(part instanceof HTMLElement) || part.id === '' || !part.hasAttribute('data-mh-good-for')) {
            return;
        }
        window.clearTimeout(lives.get(part.id));
        lives.delete(part.id);
        const seconds = Number(part.getAttribute('data-mh-good-for'));
        if (!(seconds > 0)) {
            return;
        }
        const id = part.id;
        const from = performance.now();
        const check = () => {
            const left = seconds * 1000 - (performance.now() - from);
            if (left > 0) {
                lives.set(id, window.setTimeout(check, left));
                return;
            }
            lives.delete(id);
            outlived(id);
        };
        lives.set(id, window.setTimeout(check, seconds * 1000));
    };

    /**
     * Draw a part whose life has passed with its own words for that, from the template that names it.
     *
     * @param {string} id The part.
     */
    const outlived = (id) => {
        const part = document.getElementById(id);
        const words = Array.from(document.querySelectorAll('template[data-mh-stale-for]')).find((one) => one.getAttribute('data-mh-stale-for') === id);
        if (part instanceof HTMLElement && words instanceof HTMLTemplateElement) {
            part.replaceChildren(words.content.cloneNode(true));
        }
    };

    /**
     * Start reading again each part marked data-mh-read-again that is not read yet; none while the page
     * is stopped.
     */
    const watchAgain = () => {
        for (const part of document.querySelectorAll('[data-mh-part][data-mh-read-again][id]')) {
            if (part.hasAttribute('data-mh-read-again-for')) {
                part.setAttribute('aria-live', 'polite');
            }
            if (!stopped && !watched.has(part.id)) {
                plan(part.id);
            }
        }
    };

    /**
     * Read one element of a page of the frontend for a page's own script: the first the selector finds
     * in the answer, where the answer is a page, with what would run, load or lead elsewhere removed.
     *
     * @param {string} address The page.
     * @param {RequestInit} options How it is asked.
     * @param {string} select The selector of the element.
     * @returns {Promise<Element|null>} Null where no page came, or it has no such element.
     */
    const readElement = async (address, options, select) => {
        const read = await fetchPage(address, options);
        const found = read !== null && read.page !== null ? read.page.querySelector(select) : null;
        if (found !== null) {
            clean(found);
        }
        return found;
    };

    // Taken on the window, after the scripts that listen on the document have had the sending:
    // assets/modal.js takes a form of its dialog's page, assets/listBar.js leaves the empty fields out,
    // and assets/sendOnce.js turns a second press away. Anything that fails before the request is made
    // leaves the form to the browser; once it is made, it is never made again here.
    window.addEventListener('submit', (event) => {
        const form = event.target;
        const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement)) {
            return;
        }
        const sending = sendingOf(form, submitter);
        if (!takes(form, sending)) {
            return;
        }
        if (sending.method === 'get') {
            const address = addressOf(form, submitter);
            event.preventDefault();
            browse(address, idsOf(form.getAttribute('data-mh-target')), submitter, true, form.id || null);
            return;
        }
        const data = formData(form, submitter);
        event.preventDefault();
        try {
            press(form, data, submitter, sending);
        } catch {
            sendPlain(form, submitter, sending);
        }
    });

    window.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[href][data-mh-target]') : null;
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || !(link instanceof HTMLAnchorElement) || link.matches('[data-mh-modal], [data-mh-page], [target], [download]') || link.closest('dialog') !== null
            || !ownAddress(link.href)) {
            return;
        }
        const ids = partsOf(idsOf(link.getAttribute('data-mh-target'))).map((part) => part.id);
        const tab = link.hasAttribute('data-mh-tab');
        if (ids.length === 0 || (tab && !ids.includes(TAB_PANEL))) {
            return;
        }
        event.preventDefault();
        browse(link.href, ids, link, true, null, tab);
    });

    window.addEventListener('popstate', (event) => {
        const arrived = event.state && Array.isArray(event.state.mhParts) ? event.state.mhParts : null;
        if (arrived === null || window.location.href === drawnAt) {
            return;
        }
        const left = shownIds;
        shownIds = arrived;
        const all = partsOf([...new Set([...arrived, ...left])]);
        const panel = document.getElementById(TAB_PANEL);
        const tab = all.includes(panel);
        const ids = all.filter((part) => !tab || part === panel || !panel.contains(part)).map((part) => part.id);
        if (partsHere(arrived) === null && !tab) {
            window.location.reload();
            return;
        }
        browse(window.location.href, ids, null, false, null, tab);
    });

    // A page's own script that shows part of another page of the frontend as a person types
    // (assets/search.js) asks for it here, so this script stays the one that reads an answer as a
    // document: the element is taken from the answer cleaned as a part is, and handed back to be moved in.
    document.addEventListener('mh:read', (event) => {
        const detail = event instanceof CustomEvent && event.detail ? event.detail : null;
        if (detail !== null && Array.isArray(detail.ids) && typeof detail.address === 'string' && typeof detail.answer === 'function' && ownAddress(detail.address)) {
            readParts(detail);
            return;
        }
        if (detail === null || typeof detail.address !== 'string' || typeof detail.select !== 'string' || typeof detail.answer !== 'function' || !ownAddress(detail.address)) {
            return;
        }
        detail.taken = true;
        readElement(detail.address, { method: detail.method === 'POST' ? 'POST' : 'GET', body: detail.body, headers: { Accept: 'text/html' } }, detail.select)
            .then(detail.answer, () => detail.answer(null));
    });

    /**
     * Redraw parts of this page from another read of it that a page's own script asks for as a person
     * types (mh:read with ids): drawn as a part reading itself again is, where it is still the newest ask
     * for those parts and no press redrew one of them while it was out. The script is answered whether
     * they were drawn.
     *
     * @param {{address: string, ids: unknown[], method?: string, body?: BodyInit, answer: function(boolean): void, taken?: boolean}} detail The ask.
     */
    const readParts = (detail) => {
        const ids = detail.ids.filter((id) => typeof id === 'string');
        if (partsHere(ids) === null) {
            return;
        }
        detail.taken = true;
        const key = ids.join(' ');
        const mine = (asks.get(key) || 0) + 1;
        asks.set(key, mine);
        const begun = ids.map((one) => pressed.get(one) || 0);
        fetchPage(detail.address, { method: detail.method === 'POST' ? 'POST' : 'GET', body: detail.body, headers: { Accept: 'text/html' } })
            .then((read) => {
                const fresh = asks.get(key) === mine && ids.every((one, at) => (pressed.get(one) || 0) === begun[at]);
                const drawn = fresh && read !== null && read.page !== null && read.answer.ok && thisPage(read.answer.url || detail.address)
                    && ids.every((one) => read.page.getElementById(one) !== null);
                if (drawn) {
                    apply(read.page, ids, { spot: null, quiet: true });
                }
                detail.answer(drawn);
            }, () => detail.answer(false));
    };

    /**
     * Send the form marked data-mh-idle-send by itself once the page has had nothing typed, pressed,
     * touched or changed for its seconds, by the browser's own elapsed time; every such act starts the
     * wait again. The wait does not run while the page is hidden, and starts again from the beginning
     * when it is shown. Where the form names data-mh-idle-hidden, it is sent once the page has been
     * hidden that long in one stretch, when its timer fires or, where the browser held the timer, when
     * the page is shown again. Where the form names data-mh-idle-hidden-mark, an address of the
     * frontend's own, it is sent a POST with the form's _token once each time the page becomes hidden.
     * A page without one, or with no number of seconds, is left as it is.
     */
    const idleSend = () => {
        const marked = document.querySelector('form[data-mh-idle-send]');
        const seconds = marked instanceof HTMLFormElement ? Number(marked.getAttribute('data-mh-idle-send')) : 0;
        if (!(seconds > 0)) {
            return;
        }
        const hiddenAttribute = marked.getAttribute('data-mh-idle-hidden');
        const hiddenSeconds = hiddenAttribute === null ? 0 : Number(hiddenAttribute);
        let last = performance.now();
        let hiddenSince = document.hidden ? last : null;
        let timer = 0;
        let sent = false;
        const mark = marked.getAttribute('data-mh-idle-hidden-mark');
        const sayHidden = () => {
            const token = marked.querySelector('input[name="_token"]');
            if (sent || mark === null || mark === '' || !ownAddress(mark)) {
                return;
            }
            const body = new URLSearchParams();
            if (token instanceof HTMLInputElement) {
                body.set('_token', token.value);
            }
            fetch(mark, { method: 'POST', body, credentials: 'same-origin', keepalive: true, headers: { Accept: 'text/html' } }).catch(() => {});
        };
        const send = () => {
            const form = document.querySelector('form[data-mh-idle-send]');
            if (!sent && form instanceof HTMLFormElement) {
                sent = true;
                form.requestSubmit();
            }
        };
        const check = () => {
            window.clearTimeout(timer);
            const now = performance.now();
            if (hiddenSince !== null) {
                if (!(hiddenSeconds > 0)) {
                    return;
                }
                const hiddenLeft = hiddenSeconds * 1000 - (now - hiddenSince);
                if (hiddenLeft > 0) {
                    timer = window.setTimeout(check, hiddenLeft);
                    return;
                }
                send();
                return;
            }
            const left = seconds * 1000 - (now - last);
            if (left > 0) {
                timer = window.setTimeout(check, left);
                return;
            }
            send();
        };
        ['keydown', 'pointerdown', 'input', 'change', 'wheel'].forEach((type) => {
            document.addEventListener(type, () => {
                last = performance.now();
            }, { capture: true, passive: true });
        });
        document.addEventListener('visibilitychange', () => {
            const now = performance.now();
            if (document.hidden) {
                if (hiddenSince === null) {
                    sayHidden();
                }
                hiddenSince = now;
            } else if (hiddenSince !== null) {
                const away = now - hiddenSince;
                hiddenSince = null;
                if (hiddenSeconds > 0 && away >= hiddenSeconds * 1000) {
                    send();
                    return;
                }
                last = now;
            }
            check();
        });
        check();
    };

    document.addEventListener('mh:file-not-arrived', (event) => {
        if (event.target instanceof HTMLFormElement) {
            notArrived(event.target);
        }
    });

    document.addEventListener('mh:redraw', (event) => {
        const detail = event instanceof CustomEvent && event.detail ? event.detail : {};
        if (typeof detail.address === 'string' && Array.isArray(detail.ids)) {
            redrawFrom(detail.address, detail.ids, detail.control instanceof Element ? detail.control : null);
        }
    });

    // Says to the other scripts that the parts of this page can be redrawn: assets/modal.js asks for it
    // only where this is set, and otherwise opens the page whole.
    document.documentElement.setAttribute('data-mh-parts', '');
    document.querySelectorAll('[data-mh-part][data-mh-good-for][id]').forEach(keepGood);
    sayThePagesNotices();
    watchAgain();
    idleSend();
})();
