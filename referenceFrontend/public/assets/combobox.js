// The kit's search that offers rows to pick from as a person types (resources/views/components/combobox.blade.php,
// docs/reference/frontend.md, Fields), on every page, which the page shell loads after assets/parts.js. A combobox is
// marked data-mh-combobox, with the address that answers its rows (data-mh-combobox-source), the fewest letters it
// asks with (data-mh-combobox-fewest) and what it shows before them (data-mh-combobox-before); it holds its field
// (data-mh-combobox-field), its Search (data-mh-combobox-send), a hidden field for a picked value
// (data-mh-combobox-value) with its Clear (data-mh-combobox-clear), the live region it speaks in
// (data-mh-combobox-status) and the popup under the box (data-mh-combobox-popup) with the source's own words
// (data-mh-combobox-notes), the list (data-mh-combobox-list) and the busy line (data-mh-combobox-busy).
// It acts on every combobox the page holds or later draws, in a part or in the modal, by events on the document.
//
// It follows the WAI-ARIA combobox pattern. As a person types, under the fewest letters the list closes and the
// status says how many to type; from them, after a pause, it asks assets/parts.js, the one script that reads an
// answer as a document, for the first element marked data-mh-combobox-rows of the source that names no combobox
// or names this one (the event mh:read), by POST
// with the form's fields, the words in `search` and the page's forgery secret, so no address the browser keeps,
// and no line of a log that writes addresses, holds them. The answer comes cleaned of what would run, and a newer
// word drops the answer to an older one. Its rows (data-mh-combobox-option) and its lines that cannot be picked
// (data-mh-combobox-line) go into the list, each given the role option and an id, and so do its groups
// (data-mh-combobox-group, the role group, as the system's search draws them) with the rows and lines inside;
// what the source says besides, as a refusal, stands above it; its pager (data-mh-combobox-plain) is left out.
// The list then sends mh:combobox-rows, which bubbles, so a line of pills hides what it holds already, and the
// status says how many rows can be picked, or, with none, the source's own line for no match.
//
// A row's own links and buttons are held while it stands in the list, since an option's children are presentational:
// a link keeps its address aside and a button is disabled, drawn as before, and a press of the row gives the one
// it presses back. The focus stays in the field: Down and Up move the highlight through the rows and wrap, and the field names it
// (aria-activedescendant); Alt with Down opens the list without moving. Enter, or a press on the row, presses the highlighted row's own
// control (the one marked data-mh-combobox-act, else its first link or button, a hidden one passed over, as a
// button that follows a choice of its form is hidden by assets/formFits.js), or, for a combobox that holds a
// value, writes the row's id to the hidden field and its name in the box; with nothing highlighted Enter does
// nothing while the list is open, and with the list closed it asks at once, so the words go in no address;
// only a combobox marked data-mh-combobox-opens (the header's box) sends its plain form, which opens its
// results page. Escape closes the list, and a second Escape empties the box. A press
// outside, or the focus leaving the combobox, closes it, and a press on the list keeps the focus in the field.
// A combobox that adds to a line of several (data-mh-combobox-picks="many", <x-pills-field>) hides the row picked,
// keeps the list open, and hands the row's id, name and type to the line (mh:combobox-pick, which bubbles).
// Clear empties the box and the value. A pick and a Clear send mh:rows-changed, which bubbles, so the record's
// head counts the form changed (assets/recordHead.js). Search is hidden while this script runs
// (data-mh-combobox-ready on the root, assets/app.css). Nothing is built from text, nothing in an answer runs,
// it keeps nothing and talks to no address but the frontend's own. Where parts.js is not running, each
// combobox is its plain form.
//
// A combobox in the live mode (data-mh-combobox-live, the id of a part of its page, as the results page of the
// system's search) offers no list: after the pause and from the fewest letters it asks parts.js to draw that
// part again in place from the source (mh:read with ids), by POST, and sets the page's address to the source's
// for the words once drawn. Its Search stays, and redraws the part in place too.
//
// A combobox that holds a value and names parts of its page (data-mh-combobox-redraws, their ids, with the
// address of its page, data-mh-combobox-redraw-at, and the name its value goes under there,
// data-mh-combobox-redraw-key) asks parts.js, at each pick and each Clear, to draw those parts again in place
// from that address with the value picked, or with none once cleared (mh:read with ids, by GET), so what
// follows the pick on the page, as the facts of a program picked, is drawn for it; nothing else of the form
// is drawn again, so what was typed stays. With script off the page is drawn again for the pick by its own
// button.
'use strict';

(() => {
    if (!document.documentElement.hasAttribute('data-mh-parts') || window.mhCombobox === true) {
        return;
    }
    window.mhCombobox = true;
    document.documentElement.setAttribute('data-mh-combobox-ready', '');

    /** How long typing pauses before the source is asked, in milliseconds. */
    const PAUSE = 300;

    /** The prefix given to an id in what is moved into a list, so it is never one of the page's. */
    const PREFIX = 'row-';

    /** The words the field sends, as the API names them. */
    const FIELD = 'search';

    /** What each combobox asked last, so an older answer is dropped. */
    const asked = new WeakMap();

    /** The pause before each combobox asks. */
    const pauses = new WeakMap();

    /**
     * The combobox an element stands in.
     *
     * @param {EventTarget|null} element
     * @returns {HTMLElement|null}
     */
    const boxOf = (element) => {
        const box = element instanceof Element ? element.closest('[data-mh-combobox]') : null;
        return box instanceof HTMLElement && !box.hasAttribute('data-mh-combobox-off') ? box : null;
    };

    /**
     * The parts of a combobox.
     *
     * @param {HTMLElement} box
     * @returns {{field: HTMLInputElement, popup: HTMLElement, notes: HTMLElement, list: HTMLElement, busy: HTMLElement|null, status: HTMLElement|null, value: HTMLInputElement|null, clear: HTMLElement|null, form: HTMLFormElement|null}|null}
     */
    const partsOf = (box) => {
        const field = box.querySelector('[data-mh-combobox-field]');
        const popup = box.querySelector('[data-mh-combobox-popup]');
        const notes = box.querySelector('[data-mh-combobox-notes]');
        const list = box.querySelector('[data-mh-combobox-list]');
        if (!(field instanceof HTMLInputElement) || !(popup instanceof HTMLElement) || !(notes instanceof HTMLElement) || !(list instanceof HTMLElement)) {
            return null;
        }
        const value = box.querySelector('[data-mh-combobox-value]');
        const form = box.querySelector('form');
        return {
            field,
            popup,
            notes,
            list,
            busy: box.querySelector('[data-mh-combobox-busy]'),
            status: box.querySelector('[data-mh-combobox-status]'),
            value: value instanceof HTMLInputElement ? value : null,
            clear: box.querySelector('[data-mh-combobox-clear]'),
            form: value === null && form instanceof HTMLFormElement ? form : null,
        };
    };

    /**
     * The fewest letters a combobox asks with.
     *
     * @param {HTMLElement} box
     * @returns {number}
     */
    const fewestOf = (box) => {
        const fewest = Number(box.getAttribute('data-mh-combobox-fewest'));
        return Number.isInteger(fewest) && fewest > 0 ? fewest : 1;
    };

    /**
     * Whether a combobox adds each pick to a line of several (data-mh-combobox-picks="many").
     *
     * @param {HTMLElement} box
     * @returns {boolean}
     */
    const many = (box) => box.getAttribute('data-mh-combobox-picks') === 'many';

    /**
     * Whether a combobox is a field of a larger form, holding no form of its own: one that holds a value,
     * or one that adds to a line of several.
     *
     * @param {HTMLElement} box
     * @returns {boolean}
     */
    const isField = (box) => many(box) || (partsOf(box)?.value ?? null) !== null;

    /**
     * Say something in a combobox's live region.
     *
     * @param {HTMLElement} box
     * @param {string} words
     */
    const say = (box, words) => {
        const status = partsOf(box)?.status;
        if (status instanceof HTMLElement && status.textContent !== words) {
            status.textContent = words;
        }
    };

    /**
     * The rows of an open list that can be picked, in order.
     *
     * @param {HTMLElement} list
     * @returns {HTMLElement[]}
     */
    const rowsOf = (list) => Array.from(list.querySelectorAll('[data-mh-combobox-option]')).filter((row) => row instanceof HTMLElement && !row.hidden);

    /**
     * The row highlighted, if any.
     *
     * @param {HTMLElement} list
     * @returns {HTMLElement|null}
     */
    const highlighted = (list) => rowsOf(list).find((row) => row.getAttribute('aria-selected') === 'true') || null;

    /**
     * Highlight one row, or none, and have the field name it.
     *
     * @param {HTMLElement} box
     * @param {HTMLElement|null} row
     */
    const highlight = (box, row) => {
        const parts = partsOf(box);
        if (parts === null) {
            return;
        }
        for (const one of rowsOf(parts.list)) {
            one.setAttribute('aria-selected', one === row ? 'true' : 'false');
        }
        if (row === null) {
            parts.field.removeAttribute('aria-activedescendant');
            return;
        }
        parts.field.setAttribute('aria-activedescendant', row.id);
        row.scrollIntoView({ block: 'nearest' });
    };

    /**
     * Whether a combobox's list is open.
     *
     * @param {HTMLElement} box
     * @returns {boolean}
     */
    const isOpen = (box) => {
        const parts = partsOf(box);
        return parts !== null && !parts.popup.hidden;
    };

    /**
     * Open a combobox's list where it holds something, or close it.
     *
     * @param {HTMLElement} box
     * @param {boolean} open
     */
    const show = (box, open) => {
        const parts = partsOf(box);
        if (parts === null) {
            return;
        }
        const holds = parts.list.children.length > 0 || parts.notes.children.length > 0;
        parts.popup.hidden = !(open && holds);
        parts.field.setAttribute('aria-expanded', parts.popup.hidden ? 'false' : 'true');
        if (parts.popup.hidden) {
            highlight(box, null);
        }
    };

    /**
     * Empty a combobox's list and close it.
     *
     * @param {HTMLElement} box
     */
    const empty = (box) => {
        const parts = partsOf(box);
        if (parts === null) {
            return;
        }
        asked.set(box, (asked.get(box) || 0) + 1);
        parts.list.replaceChildren();
        parts.notes.replaceChildren();
        parts.list.removeAttribute('aria-busy');
        if (parts.busy instanceof HTMLElement) {
            parts.busy.hidden = true;
        }
        show(box, false);
    };

    /**
     * Make a control inside a row of the list no control (the WAI-ARIA combobox pattern: an option's
     * children are presentational, and the focus stays in the field): a link keeps its address in
     * data-mh-combobox-href and loses its href, and any other control is disabled and marked
     * data-mh-combobox-held, which assets/app.css draws as before. The row presses it ({@see release}).
     *
     * @param {Element} control
     */
    const hold = (control) => {
        if (control instanceof HTMLAnchorElement) {
            control.setAttribute('data-mh-combobox-href', control.getAttribute('href') || '');
            control.removeAttribute('href');
        } else if (control instanceof HTMLButtonElement || control instanceof HTMLInputElement || control instanceof HTMLSelectElement || control instanceof HTMLTextAreaElement) {
            control.disabled = true;
            control.setAttribute('data-mh-combobox-held', '');
        }
    };

    /**
     * Give a held control back its href or its use, so the row can press it.
     *
     * @param {Element} control
     */
    const release = (control) => {
        if (control.hasAttribute('data-mh-combobox-href')) {
            control.setAttribute('href', control.getAttribute('data-mh-combobox-href') || '');
            control.removeAttribute('data-mh-combobox-href');
        } else if (control.hasAttribute('data-mh-combobox-held')) {
            control.removeAttribute('data-mh-combobox-held');
            control.disabled = false;
        }
    };

    /**
     * Move the rows a source answered into a combobox's list, and open it.
     *
     * @param {HTMLElement} box
     * @param {HTMLElement} rows The element marked data-mh-combobox-rows, cleaned by parts.js.
     */
    const take = (box, rows) => {
        const parts = partsOf(box);
        if (parts === null) {
            return;
        }
        const listed = [];
        const noted = [];
        for (const node of Array.from(rows.childNodes)) {
            if (!(node instanceof HTMLElement) || node.hasAttribute('data-mh-combobox-plain')) {
                continue;
            }
            const adopted = document.adoptNode(node);
            if (adopted.matches('[data-mh-combobox-option], [data-mh-combobox-line], [data-mh-combobox-group]')) {
                listed.push(adopted);
            } else {
                noted.push(adopted);
            }
        }
        const moved = [...listed, ...noted];
        for (const named of moved.flatMap((node) => [node, ...node.querySelectorAll('[id]')])) {
            if (named.id !== '') {
                named.id = PREFIX + named.id;
            }
        }
        for (const naming of moved.flatMap((node) => [node, ...node.querySelectorAll('[aria-labelledby], [aria-describedby], label[for]')])) {
            for (const attribute of ['aria-labelledby', 'aria-describedby', 'for']) {
                const names = naming.getAttribute(attribute);
                if (names !== null && names !== '') {
                    naming.setAttribute(attribute, names.split(/\s+/).map((one) => PREFIX + one).join(' '));
                }
            }
        }
        for (const group of listed.filter((node) => node.hasAttribute('data-mh-combobox-group'))) {
            group.setAttribute('role', 'group');
            for (const holder of group.querySelectorAll('*')) {
                if (holder.matches('[data-mh-combobox-option], [data-mh-combobox-line]') || holder.closest('[data-mh-combobox-option], [data-mh-combobox-line]') !== null) {
                    continue;
                }
                holder.setAttribute('role', holder.matches('h1, h2, h3, h4, h5, h6') ? 'presentation' : 'none');
            }
        }
        let at = 0;
        for (const row of listed.flatMap((node) => [node, ...node.querySelectorAll('[data-mh-combobox-option], [data-mh-combobox-line]')])) {
            if (!row.matches('[data-mh-combobox-option], [data-mh-combobox-line]')) {
                continue;
            }
            row.setAttribute('role', 'option');
            row.id = `${parts.list.id}-${at}`;
            at += 1;
            if (row.hasAttribute('data-mh-combobox-option')) {
                row.setAttribute('aria-selected', 'false');
                if (row.matches('a[href]')) {
                    row.tabIndex = -1;
                }
                for (const control of row.querySelectorAll('a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])')) {
                    hold(control);
                }
            } else {
                row.setAttribute('aria-disabled', 'true');
            }
        }
        parts.list.replaceChildren(...listed);
        parts.notes.replaceChildren(...noted);
        parts.list.removeAttribute('aria-busy');
        if (parts.busy instanceof HTMLElement) {
            parts.busy.hidden = true;
        }
        box.dispatchEvent(new CustomEvent('mh:combobox-rows', { bubbles: true }));
        const count = rowsOf(parts.list).length;
        if (count > 0) {
            say(box, count === 1 ? '1 result' : `${count} results`);
        } else {
            const none = parts.list.querySelector('[data-mh-combobox-line]');
            say(box, noted.length > 0 ? '' : (none?.textContent || '').trim() || 'No results.');
        }
        show(box, true);
    };

    /**
     * Ask a combobox's source for the rows of the words typed.
     *
     * @param {HTMLElement} box
     * @param {string} words
     */
    const ask = (box, words) => {
        const parts = partsOf(box);
        const source = box.getAttribute('data-mh-combobox-source') || '';
        if (parts === null || source === '') {
            return;
        }
        const address = new URL(source, window.location.href);
        if (address.origin !== window.location.origin) {
            return;
        }
        const body = new URLSearchParams();
        if (parts.form !== null) {
            for (const [key, sent] of new FormData(parts.form)) {
                if (typeof sent === 'string' && key !== FIELD) {
                    body.append(key, sent);
                }
            }
        }
        body.set(FIELD, words);
        const secret = document.querySelector('input[name="_token"]');
        if (!body.has('_token') && secret instanceof HTMLInputElement && secret.value !== '') {
            body.set('_token', secret.value);
        }
        const mine = (asked.get(box) || 0) + 1;
        asked.set(box, mine);
        parts.list.setAttribute('aria-busy', 'true');
        if (parts.busy instanceof HTMLElement && isOpen(box)) {
            parts.busy.hidden = false;
        }
        const read = new CustomEvent('mh:read', {
            detail: {
                address: address.href,
                method: 'POST',
                body,
                select: `[data-mh-combobox-rows=""], [data-mh-combobox-rows="${CSS.escape(box.id)}"]`,
                taken: false,
                answer: (rows) => {
                    if (asked.get(box) !== mine) {
                        return;
                    }
                    if (rows instanceof HTMLElement) {
                        take(box, rows);
                    } else {
                        empty(box);
                    }
                },
            },
        });
        document.dispatchEvent(read);
    };

    /**
     * Write a row's id and name as the value a combobox holds.
     *
     * @param {HTMLElement} box
     * @param {HTMLElement} row
     */
    const pick = (box, row) => {
        const parts = partsOf(box);
        if (parts !== null && many(box)) {
            row.hidden = true;
            highlight(box, null);
            box.dispatchEvent(new CustomEvent('mh:combobox-pick', {
                bubbles: true,
                detail: { id: row.getAttribute('data-id') || '', name: row.getAttribute('data-name') || '', type: row.getAttribute('data-type') || '' },
            }));
            return;
        }
        if (parts === null || parts.value === null) {
            return;
        }
        parts.value.value = row.getAttribute('data-id') || '';
        parts.field.value = row.getAttribute('data-name') || '';
        if (parts.clear instanceof HTMLElement) {
            parts.clear.hidden = parts.value.value === '';
        }
        empty(box);
        say(box, '');
        // The value is a choice of its form, so the parts that follow it (assets/formFits.js) follow it too.
        parts.value.dispatchEvent(new Event('change', { bubbles: true }));
        box.dispatchEvent(new CustomEvent('mh:rows-changed', { bubbles: true }));
    };

    /**
     * Press a row: write its value, or press its own control.
     *
     * @param {HTMLElement} box
     * @param {HTMLElement} row
     */
    const press = (box, row) => {
        if (isField(box)) {
            pick(box, row);
            return;
        }
        const control = row.querySelector('[data-mh-combobox-act]:not([hidden])') || (row.matches('a[href]') ? row : null)
            || row.querySelector('a[href]:not([hidden]), a[data-mh-combobox-href]:not([hidden]), button:not([disabled]):not([hidden]), button[data-mh-combobox-held]:not([hidden])');
        if (control instanceof HTMLElement) {
            release(control);
            control.click();
        }
    };

    /**
     * Empty a combobox's box, and the value it holds.
     *
     * @param {HTMLElement} box
     */
    const clear = (box) => {
        const parts = partsOf(box);
        if (parts === null) {
            return;
        }
        const held = parts.value !== null && parts.value.value !== '';
        parts.field.value = '';
        if (parts.value !== null) {
            parts.value.value = '';
        }
        if (parts.clear instanceof HTMLElement) {
            parts.clear.hidden = true;
        }
        window.clearTimeout(pauses.get(box));
        empty(box);
        say(box, '');
        if (held) {
            parts.value?.dispatchEvent(new Event('change', { bubbles: true }));
            box.dispatchEvent(new CustomEvent('mh:rows-changed', { bubbles: true }));
        }
    };

    /**
     * Redraw the part a live combobox names from its source for the words typed, and set the page's
     * address to the source's for them once drawn.
     *
     * @param {HTMLElement} box
     * @param {HTMLFormElement} form
     * @param {string} words
     */
    const redraw = (box, form, words) => {
        const part = box.getAttribute('data-mh-combobox-live') || '';
        const address = new URL(box.getAttribute('data-mh-combobox-source') || '', window.location.href);
        if (part === '' || address.origin !== window.location.origin) {
            return;
        }
        const body = new URLSearchParams();
        for (const [key, sent] of new FormData(form)) {
            if (typeof sent === 'string' && key !== FIELD) {
                body.append(key, sent);
            }
        }
        body.set(FIELD, words);
        const secret = document.querySelector('input[name="_token"]');
        if (!body.has('_token') && secret instanceof HTMLInputElement && secret.value !== '') {
            body.set('_token', secret.value);
        }
        const shown = new URL(address.href);
        shown.searchParams.set(FIELD, words);
        document.dispatchEvent(new CustomEvent('mh:read', {
            detail: {
                address: address.href,
                method: 'POST',
                body,
                ids: [part],
                taken: false,
                answer: (drawn) => {
                    const field = box.querySelector('[data-mh-combobox-field]');
                    if (drawn === true && field instanceof HTMLInputElement && field.value.trim() === words) {
                        window.history.replaceState(null, '', shown.href);
                    }
                },
            },
        }));
    };

    // A live combobox (data-mh-combobox-live, the id of a part of its page) offers no list: as a person
    // types, after the pause and from the fewest letters, the part is drawn again in place from the source,
    // as the results page draws its results.
    document.addEventListener('input', (event) => {
        const box = boxOf(event.target);
        const form = box?.querySelector('form');
        if (box === null || !box.hasAttribute('data-mh-combobox-live') || !(form instanceof HTMLFormElement) || !(event.target instanceof HTMLInputElement) || !event.target.hasAttribute('data-mh-combobox-field')) {
            return;
        }
        window.clearTimeout(pauses.get(box));
        const words = event.target.value.trim();
        if (words.length >= fewestOf(box)) {
            pauses.set(box, window.setTimeout(() => redraw(box, form, words), PAUSE));
        }
    });

    document.addEventListener('input', (event) => {
        const box = boxOf(event.target);
        const parts = box === null ? null : partsOf(box);
        if (box === null || parts === null || event.target !== parts.field) {
            return;
        }
        highlight(box, null);
        if (parts.value !== null && parts.value.value !== '') {
            parts.value.value = '';
            if (parts.clear instanceof HTMLElement) {
                parts.clear.hidden = true;
            }
            box.dispatchEvent(new CustomEvent('mh:rows-changed', { bubbles: true }));
        }
        window.clearTimeout(pauses.get(box));
        const words = parts.field.value.trim();
        const fewest = fewestOf(box);
        if (words.length < fewest && !(words === '' && box.getAttribute('data-mh-combobox-before') === 'rows')) {
            empty(box);
            say(box, words === '' ? '' : `Type ${fewest} or more letters.`);
            return;
        }
        pauses.set(box, window.setTimeout(() => ask(box, words), PAUSE));
    });

    document.addEventListener('focusin', (event) => {
        const box = boxOf(event.target);
        const parts = box === null ? null : partsOf(box);
        if (box === null || parts === null || event.target !== parts.field || box.getAttribute('data-mh-combobox-before') !== 'rows') {
            return;
        }
        if (parts.field.value.trim() === '') {
            ask(box, '');
        }
    });

    document.addEventListener('keydown', (event) => {
        const box = boxOf(event.target);
        const parts = box === null ? null : partsOf(box);
        if (box === null || parts === null || event.target !== parts.field) {
            return;
        }
        const open = isOpen(box);
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (!open) {
                show(box, true);
                if (event.altKey || !isOpen(box)) {
                    return;
                }
            }
            const rows = rowsOf(parts.list);
            if (rows.length === 0) {
                return;
            }
            const at = rows.indexOf(highlighted(parts.list));
            const step = event.key === 'ArrowDown' ? 1 : -1;
            highlight(box, rows[at < 0 ? (step > 0 ? 0 : rows.length - 1) : (at + step + rows.length) % rows.length]);
        } else if (event.key === 'Enter') {
            const row = open ? highlighted(parts.list) : null;
            if (row !== null) {
                event.preventDefault();
                press(box, row);
            } else if (open || isField(box)) {
                event.preventDefault();
            } else if (parts.form !== null && box.hasAttribute('data-mh-combobox-opens')) {
                event.preventDefault();
                window.clearTimeout(pauses.get(box));
                const send = parts.form.querySelector('[data-mh-combobox-send]');
                parts.form.requestSubmit(send instanceof HTMLButtonElement && send.type === 'submit' ? send : null);
            } else {
                event.preventDefault();
                window.clearTimeout(pauses.get(box));
                const words = parts.field.value.trim();
                const fewest = fewestOf(box);
                if (words.length >= fewest) {
                    ask(box, words);
                } else {
                    say(box, `Type ${fewest} or more letters.`);
                }
            }
        } else if (event.key === 'Escape') {
            if (open) {
                event.preventDefault();
                event.stopPropagation();
                show(box, false);
            } else if (parts.field.value !== '') {
                event.preventDefault();
                event.stopPropagation();
                clear(box);
            }
        }
    });

    document.addEventListener('mousedown', (event) => {
        const box = boxOf(event.target);
        if (box !== null && event.target instanceof Element && event.target.closest('[data-mh-combobox-popup]') !== null) {
            event.preventDefault();
        }
    });

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const box = boxOf(target);
        if (box !== null && target?.closest('[data-mh-combobox-clear]')) {
            event.preventDefault();
            clear(box);
            partsOf(box)?.field.focus();
        } else if (box !== null && isField(box)) {
            const row = target?.closest('[data-mh-combobox-option]');
            if (row instanceof HTMLElement && row.closest('[data-mh-combobox-list]') !== null) {
                event.preventDefault();
                pick(box, row);
                partsOf(box)?.field.focus();
            }
        } else if (box !== null && event.isTrusted) {
            // A row whose controls are held is pressed as Enter presses it; a control given back by an earlier press acts by itself.
            const row = target?.closest('[data-mh-combobox-option]');
            const own = target?.closest('a[href], button:not([disabled])');
            if (row instanceof HTMLElement && row.closest('[data-mh-combobox-list]') !== null && (own === null || own === row || !row.contains(own))) {
                event.preventDefault();
                press(box, row);
            }
        }
        for (const open of document.querySelectorAll('[data-mh-combobox] [data-mh-combobox-popup]:not([hidden])')) {
            const other = boxOf(open);
            if (other !== null && other !== box) {
                show(other, false);
            }
        }
    });

    document.addEventListener('change', (event) => {
        const value = event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mh-combobox-value') ? event.target : null;
        const box = value === null ? null : value.closest('[data-mh-combobox][data-mh-combobox-redraws]');
        if (!(box instanceof HTMLElement)) {
            return;
        }
        const ids = (box.getAttribute('data-mh-combobox-redraws') || '').split(' ').filter((id) => id !== '');
        const at = box.getAttribute('data-mh-combobox-redraw-at') || '';
        const key = box.getAttribute('data-mh-combobox-redraw-key') || '';
        if (ids.length === 0 || at === '' || key === '') {
            return;
        }
        const address = new URL(at, window.location.href);
        if (value.value === '') {
            address.searchParams.delete(key);
        } else {
            address.searchParams.set(key, value.value);
        }
        document.dispatchEvent(new CustomEvent('mh:read', {
            detail: { address: address.href, method: 'GET', ids, taken: false, answer: () => {} },
        }));
    });

    document.addEventListener('focusout', (event) => {
        const box = boxOf(event.target);
        if (box !== null && event.relatedTarget instanceof Node && !box.contains(event.relatedTarget)) {
            show(box, false);
        }
    });
})();
