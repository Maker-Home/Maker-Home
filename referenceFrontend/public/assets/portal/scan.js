// Reading a code with the phone's camera on the teaching card (docs/design.md POR-12, EVT-9), and on the
// kit's live scan panel. The page works without this file: a person checks in by name. The panel is drawn
// hidden, and this shows it where the browser can open a camera.
//
// Scan a code opens the camera, the one facing away from the person where there is a choice, in the
// panel's view, and a second press closes the view and stops the camera; so does the page being hidden or
// left. A camera that cannot be opened is said in the panel's answer line. The browser's own reader reads
// the picture where it has one that reads QR codes. Where it has none, the decoder is loaded once, from
// the frontend's own address the panel names (the one script this file loads), and reads frames drawn to
// a canvas that is not on the page, at most MAX_SIDE pixels on the longer side and at most one frame each
// FRAME_MS.
//
// A text read is put into the page's scan form, the form is sent with fetch, and the field is emptied at
// once. One scan is on its way at a time, the same text is never sent twice in a row, and after an answer
// nothing is read for QUIET_MS. From the page that comes back, the answer line, the class's facts, the
// roster and the count of Submit attendance are taken in place, each by its id, and the camera's view is
// left open for the next person; while a control of the roster holds the focus, or a dialog or a box of
// it is open, the roster is left as it is. A page that is not this card (a sign-in, the dialog that
// confirms it is you) is gone to. No answer within WAIT_MS ends the request, says that it may have gone
// through, and reads the card again. Where the device can, it buzzes once for a code accepted and twice
// for any other answer.
//
// Where the scan form names the parts of the page its answer redraws (data-mh-target), the text read is
// sent by the page's own sending, form.requestSubmit(), and public/assets/parts.js sends it and redraws
// those parts; this file still holds one scan at a time, the quiet time and the buzz, and counts the scan
// as answered once the parts are redrawn (the event mh:parts), or after WAIT_MS and the quiet time.
//
// Nothing is built from text: nodes are adopted from the parsed answer and a script in it never runs.
// Nothing is kept: no text read goes into a browser store, the page's address or the console, and this
// file talks to no address but the frontend's own.
'use strict';

(() => {
    const panel = document.getElementById('scanPanel');
    const form = document.getElementById('scanForm');
    if (!(panel instanceof HTMLElement) || !(form instanceof HTMLFormElement)) {
        return;
    }
    const button = panel.querySelector('button[aria-controls]');
    const view = button ? document.getElementById(button.getAttribute('aria-controls') || '') : null;
    const video = panel.querySelector('video[data-mh-scan-video]');
    const line = panel.querySelector('[role="status"]');
    const field = form.elements.namedItem('credential');
    const lost = document.getElementById('scanLost');
    const noCamera = document.getElementById('scanNoCamera');
    if (!(button instanceof HTMLButtonElement) || !(view instanceof HTMLElement) || !(video instanceof HTMLVideoElement) || !(line instanceof HTMLElement)
        || !(field instanceof HTMLInputElement) || !(lost instanceof HTMLTemplateElement) || !(noCamera instanceof HTMLTemplateElement)) {
        return;
    }
    if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function' || typeof fetch !== 'function'
        || typeof DOMParser !== 'function' || typeof AbortController !== 'function') {
        return;
    }

    /** The most pixels on the longer side of a frame the decoder reads. */
    const MAX_SIDE = 640;

    /** The milliseconds between two frames read: at most five a second. */
    const FRAME_MS = 200;

    /** The milliseconds after an answer during which nothing is read. */
    const QUIET_MS = 1500;

    /** The milliseconds a scan waits for its answer. */
    const WAIT_MS = 10000;

    /** The class of the answer line in each tone, as the kit's panel draws it. */
    const LINE_CLASS = 'mh-scan__answer';

    /** The ids of the parts of the card taken from the page a scan comes back to, the roster aside. */
    const PARTS = ['cardFacts', 'submitCounts'];

    /** The id of the roster. */
    const ROSTER = 'cardRoster';

    /** The camera's stream while the view is open; null while it is closed. */
    let stream = null;

    /** Counts each opening, so a camera granted after the view was closed is stopped at once. */
    let opening = 0;

    /** The timer of the next frame read; null for none. */
    let frame = null;

    /** Reads one frame: the text of a code in it, or null. */
    let read = null;

    /** Whether a scan is on its way. */
    let busy = false;

    /** The last text sent, which is never sent again straight after. */
    let last = null;

    /** Until when nothing is read, after an answer. */
    let quietUntil = 0;

    /** The decoder being loaded or loaded; null until it is first asked for. */
    let decoder = null;

    /** The timer that counts a scan sent in place as answered where no redraw came; null for none. */
    let unanswered = null;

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
     * Show a line of the page's own in the answer line, as a warning.
     *
     * @param {HTMLTemplateElement} template The line.
     */
    const say = (template) => {
        line.className = `${LINE_CLASS} ${LINE_CLASS}--warning`;
        line.replaceChildren(template.content.cloneNode(true));
    };

    /**
     * Buzz once for a code accepted and twice for any other answer, where the device can.
     */
    const buzz = () => {
        if (typeof navigator.vibrate !== 'function') {
            return;
        }
        const shown = panel.querySelector('[role="status"]') || line;
        try {
            navigator.vibrate(shown.classList.contains(`${LINE_CLASS}--accepted`) ? 120 : [80, 80, 80]);
        } catch {
            // The device cannot buzz now.
        }
    };

    /** Stop the camera and close the view. */
    const close = () => {
        opening += 1;
        if (frame !== null) {
            window.clearTimeout(frame);
            frame = null;
        }
        if (stream !== null) {
            stream.getTracks().forEach((track) => track.stop());
            stream = null;
        }
        video.srcObject = null;
        read = null;
        last = null;
        view.hidden = true;
        button.setAttribute('aria-expanded', 'false');
    };

    /**
     * The decoder's function, loading its file the first time.
     *
     * @returns {Promise<Function|null>} Null where it cannot be loaded.
     */
    const loadDecoder = () => {
        if (decoder === null) {
            decoder = new Promise((resolve) => {
                if (typeof window.jsQR === 'function') {
                    resolve(window.jsQR);
                    return;
                }
                const address = panel.getAttribute('data-mh-scan-decoder') || '';
                if (address === '' || !ownAddress(address)) {
                    resolve(null);
                    return;
                }
                const script = document.createElement('script');
                script.src = address;
                script.addEventListener('load', () => resolve(typeof window.jsQR === 'function' ? window.jsQR : null));
                script.addEventListener('error', () => resolve(null));
                document.head.append(script);
            }).then((found) => {
                if (found === null) {
                    decoder = null;
                }
                return found;
            });
        }
        return decoder;
    };

    /**
     * What reads a frame: the browser's own reader where it reads QR codes, or the decoder.
     *
     * @returns {Promise<Function|null>} A function that reads the video's frame now; null where nothing can.
     */
    const readerFor = async () => {
        if (typeof window.BarcodeDetector === 'function') {
            try {
                const formats = await window.BarcodeDetector.getSupportedFormats();
                if (formats.includes('qr_code')) {
                    const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
                    return async () => {
                        const found = await detector.detect(video);
                        return found.length > 0 && typeof found[0].rawValue === 'string' ? found[0].rawValue : null;
                    };
                }
            } catch {
                // The browser's reader cannot be used: the decoder reads instead.
            }
        }
        const jsQR = await loadDecoder();
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('2d', { willReadFrequently: true });
        if (jsQR === null || !context) {
            return null;
        }
        return async () => {
            const width = video.videoWidth;
            const height = video.videoHeight;
            if (width === 0 || height === 0) {
                return null;
            }
            const scale = Math.min(1, MAX_SIDE / Math.max(width, height));
            canvas.width = Math.max(1, Math.round(width * scale));
            canvas.height = Math.max(1, Math.round(height * scale));
            context.drawImage(video, 0, 0, canvas.width, canvas.height);
            const code = jsQR(context.getImageData(0, 0, canvas.width, canvas.height).data, canvas.width, canvas.height);
            return code && typeof code.data === 'string' ? code.data : null;
        };
    };

    /**
     * The answer read as a document, where it is a page.
     *
     * @param {Response} answer The answer.
     * @returns {Promise<Document|null>}
     */
    const pageOf = async (answer) => {
        if (!answer.ok || !(answer.headers.get('Content-Type') || '').includes('text/html')) {
            return null;
        }
        return new DOMParser().parseFromString(await answer.text(), 'text/html');
    };

    /**
     * Whether a page is this card as it stands: its scan form sends where this one does, and it shows
     * no refusal of the scan at the top and no dialog that confirms it is you.
     *
     * @param {Document} page The page.
     * @returns {boolean}
     */
    const isThisCard = (page) => {
        const theirs = page.getElementById('scanForm');
        return theirs !== null && theirs.getAttribute('action') === form.getAttribute('action')
            && page.querySelector('dialog[data-mh-confirm]') === null && page.getElementById('markRefused') === null;
    };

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
     * Take the card's parts from the page, in place.
     *
     * @param {Document} page The page, which is this card.
     * @param {boolean} answered Whether the page is the answer to a scan, whose line is taken even when it is empty.
     */
    const take = (page, answered) => {
        const theirs = page.getElementById('scanPanel');
        const fresh = theirs ? theirs.querySelector('[role="status"]') : null;
        if (fresh !== null && (answered || fresh.childNodes.length > 0)) {
            line.className = fresh.className;
            line.replaceChildren(...Array.from(fresh.childNodes).map((node) => document.adoptNode(node)));
        }
        PARTS.forEach((id) => swap(page, id));
        if (!rosterBusy()) {
            swap(page, ROSTER);
        }
    };

    /**
     * Fetch a page, ended after WAIT_MS.
     *
     * @param {string} address The address.
     * @param {RequestInit} options How.
     * @returns {Promise<{answer: Response, page: Document|null}|null>} Null where no answer came.
     */
    const fetchPage = async (address, options) => {
        const ending = new AbortController();
        const timer = window.setTimeout(() => ending.abort(), WAIT_MS);
        try {
            const answer = await fetch(address, { ...options, headers: { Accept: 'text/html' }, credentials: 'same-origin', signal: ending.signal });
            return { answer, page: await pageOf(answer) };
        } catch {
            return null;
        } finally {
            window.clearTimeout(timer);
        }
    };

    /**
     * Send a text read and take what comes back.
     *
     * @param {string} text The text.
     */
    const send = async (text) => {
        busy = true;
        last = text;
        field.value = text;
        const body = new URLSearchParams(new FormData(form));
        field.value = '';
        const sent = await fetchPage(form.action, { method: 'POST', body });
        if (sent !== null && sent.page !== null && !isThisCard(sent.page)) {
            window.location.assign(sent.answer.url || window.location.href);
            return;
        }
        if (sent !== null && sent.page !== null) {
            take(sent.page, true);
        } else {
            say(lost);
            const again = await fetchPage(window.location.href, { method: 'GET' });
            if (again !== null && again.page !== null && isThisCard(again.page)) {
                take(again.page, false);
            }
        }
        buzz();
        quietUntil = Date.now() + QUIET_MS;
        busy = false;
    };

    /**
     * Whether a text read is sent by the page's own sending, for the parts' script to send in place.
     *
     * @returns {boolean}
     */
    const inPlace = () => form.hasAttribute('data-mh-target') && document.documentElement.hasAttribute('data-mh-parts')
        && typeof form.requestSubmit === 'function';

    /** A scan sent in place is answered: buzz, and read nothing for the quiet time. */
    const answered = () => {
        if (unanswered === null) {
            return;
        }
        window.clearTimeout(unanswered);
        unanswered = null;
        buzz();
        quietUntil = Date.now() + QUIET_MS;
        busy = false;
    };

    /**
     * Send a text read by the page's own sending, and wait for its parts to be redrawn.
     *
     * @param {string} text The text.
     */
    const sendInPlace = (text) => {
        busy = true;
        last = text;
        field.value = text;
        unanswered = window.setTimeout(answered, WAIT_MS + QUIET_MS);
        form.requestSubmit();
        field.value = '';
    };

    /** Read a frame, send what it holds, and read the next. */
    const tick = async () => {
        frame = null;
        const reading = read;
        if (stream === null || reading === null) {
            return;
        }
        if (!busy && Date.now() >= quietUntil && video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA) {
            let text = null;
            try {
                text = await reading();
            } catch {
                text = null;
            }
            if (typeof text === 'string' && stream !== null && read === reading) {
                text = text.replace(/\r?\n$/, '');
                if (text.trim() !== '' && text !== last) {
                    if (inPlace()) {
                        sendInPlace(text);
                    } else {
                        send(text);
                    }
                }
            }
        }
        if (stream !== null && read === reading) {
            frame = window.setTimeout(tick, FRAME_MS);
        }
    };

    /** Open the camera in the view and start reading. */
    const open = async () => {
        opening += 1;
        const mine = opening;
        view.hidden = false;
        button.setAttribute('aria-expanded', 'true');
        let granted = null;
        try {
            granted = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
        } catch {
            granted = null;
        }
        if (mine !== opening) {
            if (granted !== null) {
                granted.getTracks().forEach((track) => track.stop());
            }
            return;
        }
        if (granted === null) {
            close();
            say(noCamera);
            return;
        }
        stream = granted;
        video.srcObject = stream;
        try {
            await video.play();
        } catch {
            // The picture shows once the browser plays it; reading waits for a frame.
        }
        const reader = await readerFor();
        if (mine !== opening) {
            return;
        }
        if (reader === null) {
            close();
            say(noCamera);
            return;
        }
        read = reader;
        tick();
    };

    button.addEventListener('click', () => {
        if (button.getAttribute('aria-expanded') === 'true') {
            close();
        } else {
            open();
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            close();
        }
    });
    window.addEventListener('pagehide', close);
    document.addEventListener('mh:parts', answered);
    panel.hidden = false;
})();
