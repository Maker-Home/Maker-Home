// The codes a person scans with their own phone on a roster (docs/design.md EVT-40, AGR-6, POR-12): the
// event walk-in's on the teaching card (#walkInPanel), and the code to sign the waiver (#signingPanel) on
// the teaching card and on the admin's attendance page. The page works without this file: it makes the
// code and says what to do, and in place of the code it asks for scripts.
//
// It draws each open code as a QR code: a panel holds the address the code opens, and this draws it as
// one SVG path, black on a white square, with the committed encoder, which it loads once, from the
// frontend's own address a panel names (the one script this file loads).
//
// Where the encoder cannot be loaded, the sentence the panel holds for that stands in place of the code.
//
// While a panel says the page is live (a code is open, a person pays, or a link to sign is open), it reads
// the page again each POLL_MS, with the header REFRESH_HEADER, which leaves what the last press kept for
// the next page to that page, and takes in place, each by its id, each panel, the line that counts who is
// paying, the hidden forms, the class's facts, the count of Submit attendance and the roster; while a control of the roster holds the focus, or a dialog
// or a box of it is open, the roster is left as it is. The scan panel and its camera are not touched. The
// page with a refusal at its top or the dialog that confirms it is you is not taken, and is read again
// later. Any other answer that is not the page with its panels (a sign-in, an error) removes the codes
// from the page and stops the reads. It stops too when no panel says the page is live, and while the page
// is hidden; it reads again when the page is shown.
//
// Where the page redraws its parts in place (public/assets/parts.js), each panel is found again by its id
// once they are redrawn (the event mh:parts), its code drawn again where it holds one, and the reads
// planned again.
//
// Nothing is built from text: nodes are adopted from the parsed page and a script in it never runs.
// Nothing is kept: the address is in no browser store, no page address and no console line, and this
// file talks to no address but the frontend's own.
'use strict';

(() => {
    /** The ids of the panels a code is drawn in. */
    const PANEL_IDS = ['walkInPanel', 'signingPanel'];

    const panels = PANEL_IDS.map((id) => document.getElementById(id)).filter((found) => found instanceof HTMLElement);
    if (panels.length === 0 || typeof fetch !== 'function' || typeof DOMParser !== 'function' || typeof AbortController !== 'function') {
        return;
    }

    /** The milliseconds between two reads of the card. */
    const POLL_MS = 5000;

    /** The milliseconds a read waits for its answer. */
    const WAIT_MS = 10000;

    /** The empty modules drawn round the code. */
    const MARGIN = 2;

    const SVG = 'http://www.w3.org/2000/svg';

    /** The header the card is read again with (ShowTeachingCard::REFRESH_HEADER). */
    const REFRESH_HEADER = 'MH-Refresh';

    /** Whether the reads have stopped for good, the card no longer answering. */
    let stopped = false;

    /** The ids of the parts taken from the page read again, the panels and the roster aside. */
    const PARTS = ['walkInPaying', 'walkInForms', 'signingForms', 'cardFacts', 'submitCounts'];

    /** The id of the roster. */
    const ROSTER = 'cardRoster';

    /** The timer of the next read; null for none. */
    let timer = null;

    /** Whether a read is on its way. */
    let busy = false;

    /** The address of the code drawn now in each panel, by the panel's id; none while none is. */
    const drawnText = new Map();

    /** The encoder being loaded or loaded; null until it is first asked for. */
    let encoder = null;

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
     * The encoder's function, loading its file the first time.
     *
     * @returns {Promise<Function|null>} Null where it cannot be loaded.
     */
    const loadEncoder = () => {
        if (encoder === null) {
            encoder = new Promise((resolve) => {
                if (typeof window.qrcode === 'function') {
                    resolve(window.qrcode);
                    return;
                }
                const address = panels.map((panel) => panel.getAttribute('data-mh-walk-in-encoder') || '').find((named) => named !== '') || '';
                if (address === '' || !ownAddress(address)) {
                    resolve(null);
                    return;
                }
                const script = document.createElement('script');
                script.src = address;
                script.addEventListener('load', () => resolve(typeof window.qrcode === 'function' ? window.qrcode : null));
                script.addEventListener('error', () => resolve(null));
                document.head.append(script);
            }).then((found) => {
                if (found === null) {
                    encoder = null;
                }
                return found;
            });
        }
        return encoder;
    };

    /**
     * The SVG path of a code's dark modules, a run of a row at a time.
     *
     * @param {number} count The modules on a side.
     * @param {function(number, number): boolean} isDark Whether a module is dark.
     * @returns {string}
     */
    const pathOf = (count, isDark) => {
        const parts = [];
        for (let row = 0; row < count; row += 1) {
            let column = 0;
            while (column < count) {
                if (!isDark(row, column)) {
                    column += 1;
                    continue;
                }
                const start = column;
                while (column < count && isDark(row, column)) {
                    column += 1;
                }
                const run = column - start;
                parts.push('M' + (start + MARGIN) + ' ' + (row + MARGIN) + 'h' + run + 'v1h-' + run + 'z');
            }
        }
        return parts.join('');
    };

    /**
     * Draw the open code, where a panel holds one, in its place.
     *
     * @param {HTMLElement} panel The panel.
     */
    const draw = async (panel) => {
        const holder = panel.querySelector('[data-mh-walk-in-code]');
        if (!(holder instanceof HTMLElement) || !(holder.parentElement instanceof HTMLElement)) {
            return;
        }
        const text = holder.getAttribute('data-mh-walk-in-code') || '';
        const qrcode = await loadEncoder();
        if (text === '' || !holder.isConnected || stopped) {
            return;
        }
        if (qrcode === null) {
            const failed = holder.parentElement.querySelector('[data-mh-walk-in-failed]');
            if (failed instanceof HTMLElement) {
                failed.hidden = false;
                holder.parentElement.replaceChildren(failed);
            }
            return;
        }
        const code = qrcode(0, 'M');
        code.addData(text, 'Byte');
        code.make();
        const count = code.getModuleCount();
        const side = String(count + 2 * MARGIN);
        const svg = document.createElementNS(SVG, 'svg');
        svg.setAttribute('viewBox', '0 0 ' + side + ' ' + side);
        svg.setAttribute('shape-rendering', 'crispEdges');
        svg.setAttribute('focusable', 'false');
        svg.setAttribute('aria-hidden', 'true');
        const ground = document.createElementNS(SVG, 'rect');
        ground.setAttribute('width', side);
        ground.setAttribute('height', side);
        ground.setAttribute('fill', '#fff');
        const path = document.createElementNS(SVG, 'path');
        path.setAttribute('d', pathOf(count, (row, column) => code.isDark(row, column)));
        path.setAttribute('fill', '#000');
        svg.append(ground, path);
        holder.parentElement.replaceChildren(svg);
        drawnText.set(panel.id, text);
    };

    /**
     * Whether a code is open, a person pays or a link is open, as a panel last said.
     *
     * @returns {boolean}
     */
    const live = () => panels.some((panel) => panel.getAttribute('data-mh-walk-in-live') === 'true');

    /**
     * Whether a person is in the middle of something on the roster: a control of it holds the focus, or
     * a box of it or a dialog is open.
     *
     * @returns {boolean}
     */
    const rosterBusy = () => {
        const roster = document.getElementById(ROSTER);
        const focused = document.activeElement;
        return roster !== null && ((focused instanceof Element && focused !== document.body && roster.contains(focused))
            || roster.querySelector('details[open]') !== null || document.querySelector('dialog[open]') !== null);
    };

    /**
     * Move the nodes of an element of the page into the element of the same id here.
     *
     * @param {Document} page The page.
     * @param {string} id The id.
     */
    const swap = (page, id) => {
        const here = document.getElementById(id);
        const there = page.getElementById(id);
        if (here !== null && there !== null) {
            here.replaceChildren(...Array.from(there.childNodes).map((node) => document.adoptNode(node)));
        }
    };

    /**
     * Whether a page is this page: it holds each of its panels.
     *
     * @param {Document} page The page.
     * @returns {boolean}
     */
    const isThisCard = (page) => panels.every((panel) => page.getElementById(panel.id) !== null);

    /**
     * Whether the card as it stands may be taken: it shows no refusal at the top and no dialog that
     * confirms it is you, which are the person's own page to draw.
     *
     * @param {Document} page The page, which is this card.
     * @returns {boolean}
     */
    const takeable = (page) => page.querySelector('dialog[data-mh-confirm]') === null && page.getElementById('markRefused') === null;

    /** Remove the codes from the page and stop reading it: it no longer answers as this page. */
    const stop = () => {
        stopped = true;
        drawnText.clear();
        panels.forEach((panel) => {
            panel.setAttribute('data-mh-walk-in-live', 'false');
            panel.querySelectorAll('[data-mh-walk-in-code], .mh-code__place > svg').forEach((node) => node.remove());
        });
        if (timer !== null) {
            window.clearTimeout(timer);
            timer = null;
        }
    };

    /**
     * Take the page's parts from the page read again, in place. A panel is taken only where it changed,
     * so an open code is not drawn again each read.
     *
     * @param {Document} page The page, which is this page.
     */
    const take = (page) => {
        panels.forEach((panel) => {
            const theirs = page.getElementById(panel.id);
            panel.setAttribute('data-mh-walk-in-live', theirs.getAttribute('data-mh-walk-in-live') || 'false');
            const fresh = theirs.querySelector('[data-mh-walk-in-code]');
            const drawn = drawnText.get(panel.id);
            const same = fresh !== null && drawn !== undefined && panel.querySelector('[data-mh-walk-in-code]') === null
                && fresh.getAttribute('data-mh-walk-in-code') === drawn;
            if (!same) {
                drawnText.delete(panel.id);
                swap(page, panel.id);
                draw(panel);
            }
        });
        PARTS.forEach((id) => swap(page, id));
        if (!rosterBusy()) {
            swap(page, ROSTER);
        }
    };

    /** Read the card again and take what changed, then plan the next read. */
    const read = async () => {
        timer = null;
        if (busy || document.hidden || !live()) {
            return;
        }
        busy = true;
        const ending = new AbortController();
        const waiting = window.setTimeout(() => ending.abort(), WAIT_MS);
        try {
            const answer = await fetch(window.location.href, { method: 'GET', headers: { Accept: 'text/html', [REFRESH_HEADER]: '1' }, credentials: 'same-origin', signal: ending.signal });
            const page = answer.ok && (answer.headers.get('Content-Type') || '').includes('text/html')
                ? new DOMParser().parseFromString(await answer.text(), 'text/html') : null;
            if (page === null || !isThisCard(page)) {
                stop();
            } else if (takeable(page)) {
                take(page);
            }
        } catch {
            // No answer: the next read tries again.
        } finally {
            window.clearTimeout(waiting);
            busy = false;
        }
        plan();
    };

    /** Plan the next read, while a panel says the page is live and the page is shown. */
    const plan = () => {
        if (timer === null && !stopped && live() && !document.hidden) {
            timer = window.setTimeout(read, POLL_MS);
        }
    };

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            if (timer !== null) {
                window.clearTimeout(timer);
                timer = null;
            }
            return;
        }
        plan();
    });
    /**
     * Find each panel again by its id after the page's parts were redrawn, draw the code it holds now,
     * and plan the next read.
     */
    const findAgain = () => {
        PANEL_IDS.forEach((id) => {
            const found = document.getElementById(id);
            const at = panels.findIndex((panel) => panel.id === id);
            if (!(found instanceof HTMLElement) || at === -1) {
                return;
            }
            panels[at] = found;
            if (found.querySelector('[data-mh-walk-in-code]') !== null) {
                drawnText.delete(id);
                draw(found);
            }
        });
        plan();
    };

    document.addEventListener('mh:parts', findAgain);
    panels.forEach((panel) => draw(panel));
    plan();
})();
