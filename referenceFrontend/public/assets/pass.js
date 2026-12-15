// The session pass's page (resources/views/public/registrations/pass.blade.php, docs/design.md EVT-33), and
// no other page, loads this file, after the committed encoder (App\Support\Portal\PortalShell::ENCODER).
//
// The pass is the part of the page's address after `#`, which a browser sends to no server. This file
// reads it there and draws it as a QR code, at error level M, as one SVG path, black on a white square,
// in the page's holder (#passCode). Where the text after `#` is not a pass (`mhp_` and 43 letters and
// digits), it shows the holder's line that the link is not complete in place of the code. Where the
// encoder did not load, it shows the line that the code could not be drawn. Once the code is drawn it
// shows Print, which prints the page.
//
// The page's shell has links that change the part after `#`: the phone's menu button (`#menu`), its close
// button (`#`) and the skip link (`#main`). Each works by the fragment alone (the menu is opened by the
// `:target` of its id, the skip link by the browser's own move to its id). Once the pass is read and well
// formed, each later change of the fragment puts the pass's fragment back on the same address with
// `history.replaceState`, which adds nothing to the history and changes no `:target`, so the menu stays as
// it was, the focus stays where the skip link put it, and a reload still shows the pass.
//
// The pass goes nowhere: this file sends nothing to any address, writes the pass into no link, form,
// attribute, cookie, browser store or console line, and never shows it as text. The code's picture is the
// one thing drawn from it.
'use strict';

(() => {
    const holder = document.getElementById('passCode');
    if (!(holder instanceof HTMLElement)) {
        return;
    }

    /** The shape of a pass: `mhp_` and 43 letters and digits. */
    const PASS = /^mhp_[A-Za-z0-9]{43}$/;

    /** The empty modules drawn round the code. */
    const MARGIN = 2;

    const SVG = 'http://www.w3.org/2000/svg';

    /**
     * Show one of the holder's hidden lines in place of everything else in it.
     *
     * @param {string} mark The line's mark.
     */
    const showLine = (mark) => {
        const line = holder.querySelector('[' + mark + ']');
        if (line instanceof HTMLElement) {
            line.hidden = false;
            holder.replaceChildren(line);
        }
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

    const passText = window.location.hash.slice(1);
    if (!PASS.test(passText)) {
        showLine('data-mh-pass-incomplete');
        return;
    }
    window.addEventListener('hashchange', () => {
        if (window.location.hash !== '#' + passText) {
            window.history.replaceState(window.history.state, '', '#' + passText);
        }
    });
    if (typeof window.qrcode !== 'function') {
        showLine('data-mh-pass-failed');
        return;
    }

    const code = window.qrcode(0, 'M');
    code.addData(passText, 'Byte');
    code.make();
    const count = code.getModuleCount();
    const side = String(count + 2 * MARGIN);
    const svg = document.createElementNS(SVG, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + side + ' ' + side);
    svg.setAttribute('shape-rendering', 'crispEdges');
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', 'Your pass as a QR code');
    const ground = document.createElementNS(SVG, 'rect');
    ground.setAttribute('width', side);
    ground.setAttribute('height', side);
    ground.setAttribute('fill', '#fff');
    const path = document.createElementNS(SVG, 'path');
    path.setAttribute('d', pathOf(count, (row, column) => code.isDark(row, column)));
    path.setAttribute('fill', '#000');
    svg.append(ground, path);
    holder.replaceChildren(svg);

    const print = document.querySelector('[data-mh-pass-print]');
    if (print instanceof HTMLButtonElement) {
        print.hidden = false;
        print.addEventListener('click', () => window.print());
    }
})();
