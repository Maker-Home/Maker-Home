// The codes a person scans with their own phone (docs/design.md EVT-40, AGR-6, POR-12): the session
// walk-in's (#walkInPanel) and the code to sign (#signingPanel), which the teaching card and the admin's
// attendance page open in the kit's modal, and those a page draws of its own (onboarding's code to sign,
// an option's code to pay). The page works without this file: it makes the code and says what to do, and
// in place of the code it asks for scripts.
//
// It draws each open code as a QR code: a panel holds the address the code opens, and this draws it as
// one SVG path, black on a white square, with the committed encoder, which it loads once, from the
// frontend's own address a panel names (the one script this file loads).
//
// Where the encoder cannot be loaded, the sentence the panel holds for that stands in place of the code.
//
// The page redraws its parts in place (public/assets/parts.js) after a press, and the modal shows a page in
// its dialog (public/assets/modal.js), which runs none of the page's scripts: the page that opens it loads
// this file. Each time parts are redrawn (the event mh:parts) or the dialog shows a page (mh:modal-shown),
// each panel is found again by its id and the code it holds now is drawn. This file reads no page and keeps nothing: the address is in no browser store, no page address
// and no console line.
'use strict';

(() => {
    /** The ids of the panels a code is drawn in. */
    const PANEL_IDS = ['walkInPanel', 'signingPanel'];

    if (PANEL_IDS.every((id) => document.getElementById(id) === null) && document.querySelector('dialog[data-mh-modal]') === null) {
        return;
    }

    /** The empty modules drawn round the code. */
    const MARGIN = 2;

    const SVG = 'http://www.w3.org/2000/svg';

    /** The encoder being loaded or loaded; null until it is first asked for. */
    let encoder = null;

    /**
     * The panels as the page holds them now.
     *
     * @returns {HTMLElement[]}
     */
    const panels = () => PANEL_IDS.map((id) => document.getElementById(id)).filter((found) => found instanceof HTMLElement);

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
                const address = panels().map((panel) => panel.getAttribute('data-mh-walk-in-encoder') || '').find((named) => named !== '') || '';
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
        if (text === '' || !holder.isConnected) {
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
    };

    /** Draw the code each panel holds now. */
    const drawAll = () => panels().forEach((panel) => draw(panel));

    document.addEventListener('mh:parts', drawAll);
    document.addEventListener('mh:modal-shown', drawAll);
    drawAll();
})();
