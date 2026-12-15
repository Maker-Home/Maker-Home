/*
 * The Wi-Fi fields of the page that shows a piece of hardware's key once (docs/design.md HW-4): as the
 * name and the password are typed, the QR code is drawn again in the browser to hold the key, one space,
 * the server's address, one space and the server's certificate fingerprint where the page shows one, one
 * more space and the standard Wi-Fi code, all on one line, since a scanner
 * sends each line as a scan of its own. With the name empty the code is the key's alone, as the server
 * drew it, and the device leaves its network as it is. Nothing typed here is sent anywhere:
 * the fields belong to no form, and nothing is kept.
 */
(() => {
    'use strict';

    const MARGIN = 4;
    const SVG = 'http://www.w3.org/2000/svg';

    const root = document.querySelector('[data-mh-wifi]');
    const encoder = window.qrcode;
    if (root === null || typeof encoder !== 'function') {
        return;
    }
    const picture = document.querySelector('[data-testid="keyQr"]');
    const key = document.getElementById('shownKey');
    const address = document.getElementById('serverUrl');
    const fingerprint = document.getElementById('serverCertificateFingerprint');
    const name = root.querySelector('[data-mh-wifi-name]');
    const password = root.querySelector('[data-mh-wifi-password]');
    const security = root.querySelector('[data-mh-wifi-security]');
    const passwordRow = root.querySelector('[data-mh-wifi-password-row]');
    const first = picture === null ? '' : picture.getAttribute('src');
    if (picture === null || key === null || address === null || name === null || password === null || security === null) {
        return;
    }

    /**
     * A value of the Wi-Fi code with each of backslash, semicolon, comma, colon and quote escaped.
     *
     * @param {string} value The value.
     * @returns {string} The value, escaped.
     */
    const escaped = (value) => value.replace(/[\;,:"]/g, (character) => '\\' + character);

    /**
     * The text the code holds.
     *
     * @returns {string} The key, the address and the fingerprint where there is one, and the Wi-Fi code after them where a name is typed.
     */
    const text = () => {
        const keyLine = key.value + ' ' + address.value + (fingerprint === null ? '' : ' ' + fingerprint.value);
        if (name.value === '') {
            return keyLine;
        }
        const open = security.value === 'nopass';
        const wifi = 'WIFI:T:' + security.value + ';S:' + escaped(name.value) + ';' + (open ? '' : 'P:' + escaped(password.value) + ';') + ';';

        return keyLine + ' ' + wifi;
    };

    /**
     * One SVG path for the dark modules of a code.
     *
     * @param {object} code The made code.
     * @returns {string} The path.
     */
    const pathOf = (code) => {
        const count = code.getModuleCount();
        let path = '';
        for (let row = 0; row < count; row++) {
            for (let column = 0; column < count; column++) {
                if (code.isDark(row, column)) {
                    path += 'M' + (column + MARGIN) + ' ' + (row + MARGIN) + 'h1v1h-1z';
                }
            }
        }

        return path;
    };

    /** Draw the code again from what is typed. */
    const draw = () => {
        passwordRow.hidden = security.value === 'nopass';
        if (name.value === '') {
            picture.setAttribute('src', first);

            return;
        }
        const code = encoder(0, 'L');
        code.addData(text(), 'Byte');
        code.make();
        const side = String(code.getModuleCount() + 2 * MARGIN);
        const svg = '<svg xmlns="' + SVG + '" viewBox="0 0 ' + side + ' ' + side + '" shape-rendering="crispEdges"><rect width="' + side + '" height="' + side + '" fill="#fff"/><path d="' + pathOf(code) + '" fill="#000"/></svg>';
        picture.setAttribute('src', 'data:image/svg+xml;base64,' + btoa(svg));
    };

    for (const field of [name, password, security]) {
        field.addEventListener('input', draw);
    }
    draw();
})();
