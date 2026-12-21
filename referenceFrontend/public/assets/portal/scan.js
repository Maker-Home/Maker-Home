// Reading a code with the phone's camera (docs/design.md POR-12, EVT-9): on the teaching card's scan page, which
// the card's Scan opens in the kit's modal, on a page that draws a scan panel of its own (onboarding, a check-in
// tablet, a device's set-up) and on the kit's live scan panel. The page works without this file: a person
// checks in by name, and the scan page takes a code typed. The panel is drawn hidden, and this shows it where
// the browser can open a camera.
//
// In the modal. The modal runs no script of the page it shows (public/assets/modal.js), so the page that opens
// the scan page loads this file. Each time the dialog shows a page (the event mh:modal-shown) that holds the
// panel, the panel is shown and the camera opened at once, with no press; where the browser can open no camera,
// the answer line says so. The scan page draws its answers in the same dialog, so after a scan the dialog shows
// the page again, and the camera is kept as across a redraw of the panel (below). Once the dialog closes
// (mh:modal-closed), or shows a page without the panel, the camera is stopped.
//
// Scan a code opens the camera, the one facing away from the person where there is a choice, in the
// panel's view, and a second press closes the view and stops the camera; so does the page being hidden or
// left. A camera that cannot be opened is said in the panel's answer line. The browser's own reader reads
// the picture where it has one that reads QR codes. Where it has none, the decoder is loaded once, from
// the frontend's own address the panel names (the one script this file loads), and reads frames drawn to
// a canvas that is not on the page, at most MAX_SIDE pixels on the longer side and at most one frame each
// FRAME_MS.
//
// A text read is put into the page's scan form and sent by the page's own sending, form.requestSubmit(),
// and the field is emptied at once. On a page of its own the form names the parts of the page its answer
// redraws (data-mh-target), so public/assets/parts.js sends it and draws the answer in place: the panel with
// its answer line and its offers; in the modal, the modal sends it and shows the page that answers it. With
// neither script, the form is sent as an ordinary form and the page is drawn whole. One scan is on its
// way at a time, the same text is never sent twice in a row, and once its answer is drawn (the event
// mh:parts, for the part that holds the panel, or mh:modal-shown), or after WAIT_MS and the quiet time,
// nothing is read for QUIET_MS. Where the device can, it buzzes once for a code accepted and twice for any
// other answer.
//
// A panel drawn on a device people share may ask for its camera to be released sooner: where it is
// marked data-mh-scan-close-on-send, the camera stops as soon as the page's scan form is sent, by the
// camera or by a desk scanner, and where it is marked data-mh-scan-idle, in seconds, it stops once the
// page has had nothing typed, pressed or touched for that long while the camera is open. A panel with
// neither keeps the camera as below.
//
// The camera stays open across every redraw of the panel: the panel, its form, its field, its button and
// its view are found again by their ids each time they are used, and once the panel is redrawn the
// camera's video element, which this file keeps from the first panel it finds, is put back into the new
// panel's view, which is shown again while the camera is open. The modal's page is parsed apart from the
// document and its nodes adopted into it, and a video element born that way shows no picture in some
// browsers, so in the modal this file makes the video element itself, in the document, and puts it in the
// panel's view in place of the one drawn.
//
// This file reads no answer and builds nothing from text. Nothing is kept: no text read goes into a
// browser store, the page's address or the console, and this file talks to no address but the
// frontend's own.
'use strict';

(() => {
    const drawn = document.getElementById('scanPanel');
    const dialog = document.querySelector('dialog[data-mh-modal]');
    const atLoad = drawn instanceof HTMLElement && drawn.querySelector('video[data-mh-scan-video]') instanceof HTMLVideoElement
        && document.getElementById('scanForm') instanceof HTMLFormElement;
    const cameras = Boolean(navigator.mediaDevices) && typeof navigator.mediaDevices.getUserMedia === 'function';
    if (!(atLoad && cameras) && !(dialog instanceof HTMLDialogElement)) {
        return;
    }

    /** The most pixels on the longer side of a frame the decoder reads. */
    const MAX_SIDE = 640;

    /** The milliseconds between two frames read: at most five a second. */
    const FRAME_MS = 200;

    /** The milliseconds after an answer during which nothing is read. */
    const QUIET_MS = 1500;

    /** The milliseconds a scan waits for its answer to be drawn before the next may be read. */
    const WAIT_MS = 15000;

    /** The class of the answer line in each tone, as the kit's panel draws it. */
    const LINE_CLASS = 'mh-scan__answer';

    /** The camera's video element, kept across every redraw of the panel; null until a panel is first found. */
    let video = atLoad ? drawn.querySelector('video[data-mh-scan-video]') : null;

    /** Whether the camera serves the panel the modal shows, and so stops when the modal closes. */
    let inModal = false;

    /** The camera's stream while the view is open; null while it is closed. */
    let stream = null;

    /** Whether the view is open, which it stays across a redraw of the panel. */
    let viewOpen = false;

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

    /** The timer that counts a scan as answered where no redraw came; null for none. */
    let unanswered = null;

    /**
     * The scan panel as the page holds it now.
     *
     * @returns {HTMLElement|null}
     */
    const panel = () => {
        const found = document.getElementById('scanPanel');
        return found instanceof HTMLElement ? found : null;
    };

    /**
     * The scan form as the page holds it now.
     *
     * @returns {HTMLFormElement|null}
     */
    const form = () => {
        const found = document.getElementById('scanForm');
        return found instanceof HTMLFormElement ? found : null;
    };

    /**
     * The panel's button, which opens and closes the view, as the page holds it now.
     *
     * @returns {HTMLButtonElement|null}
     */
    const button = () => {
        const found = panel()?.querySelector('button[aria-controls]');
        return found instanceof HTMLButtonElement ? found : null;
    };

    /**
     * The view the button opens, as the page holds it now.
     *
     * @returns {HTMLElement|null}
     */
    const view = () => {
        const found = document.getElementById(button()?.getAttribute('aria-controls') || '');
        return found instanceof HTMLElement ? found : null;
    };

    /**
     * The panel's answer line, as the page holds it now.
     *
     * @returns {HTMLElement|null}
     */
    const line = () => {
        const found = panel()?.querySelector('[role="status"]');
        return found instanceof HTMLElement ? found : null;
    };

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

    /** Show in the answer line, as a warning, that the camera could not be opened. */
    const sayNoCamera = () => {
        const shown = line();
        const template = document.getElementById('scanNoCamera');
        if (shown !== null && template instanceof HTMLTemplateElement) {
            shown.className = `${LINE_CLASS} ${LINE_CLASS}--warning`;
            shown.replaceChildren(template.content.cloneNode(true));
        }
    };

    /**
     * Buzz once for a code accepted and twice for any other answer, where the device can.
     */
    const buzz = () => {
        if (typeof navigator.vibrate !== 'function') {
            return;
        }
        const shown = line();
        try {
            navigator.vibrate(shown !== null && shown.classList.contains(`${LINE_CLASS}--accepted`) ? 120 : [80, 80, 80]);
        } catch {
            // The device cannot buzz now.
        }
    };

    /**
     * Show the view and set the button as the camera stands, on the panel the page holds now.
     */
    const showView = () => {
        const shown = view();
        if (shown !== null) {
            shown.hidden = !viewOpen;
        }
        button()?.setAttribute('aria-expanded', viewOpen ? 'true' : 'false');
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
        if (video !== null) {
            video.srcObject = null;
        }
        read = null;
        last = null;
        viewOpen = false;
        showView();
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
                const address = panel()?.getAttribute('data-mh-scan-decoder') || '';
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

    /** A scan is answered: buzz, and read nothing for the quiet time. */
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
     * Send a text read by the page's own sending, and wait for its answer to be drawn.
     *
     * @param {string} text The text.
     */
    const send = (text) => {
        const sending = form();
        const field = sending ? sending.elements.namedItem('credential') : null;
        if (sending === null || !(field instanceof HTMLInputElement)) {
            return;
        }
        busy = true;
        last = text;
        field.value = text;
        unanswered = window.setTimeout(answered, WAIT_MS + QUIET_MS);
        if (typeof sending.requestSubmit === 'function') {
            sending.requestSubmit();
        } else {
            sending.submit();
        }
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
                    send(text);
                }
            }
        }
        if (stream !== null && read === reading) {
            frame = window.setTimeout(tick, FRAME_MS);
        }
    };

    /** Open the camera in the view and start reading. */
    const open = async () => {
        if (video === null) {
            return;
        }
        opening += 1;
        const mine = opening;
        viewOpen = true;
        showView();
        waitIdle();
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
            sayNoCamera();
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
            sayNoCamera();
            return;
        }
        read = reader;
        tick();
    };

    /**
     * A video element made in this document, marked and set as the one drawn: muted, playing in place, so
     * the browser plays the camera's stream in it without a press.
     *
     * @param {HTMLVideoElement} drawnVideo The video element the page drew.
     * @returns {HTMLVideoElement}
     */
    const ownVideo = (drawnVideo) => {
        const made = document.createElement('video');
        made.setAttribute('data-mh-scan-video', '');
        made.setAttribute('playsinline', '');
        made.setAttribute('muted', '');
        made.playsInline = true;
        made.muted = true;
        made.autoplay = true;
        made.className = drawnVideo.className;
        return made;
    };

    /**
     * Show the panel the page holds now, with the camera's video in its view, and the view as it stands;
     * the first panel found gives the video that is kept, made anew in this document where the panel is
     * the modal's.
     *
     * @param {HTMLElement} here The panel.
     */
    const placeVideo = (here) => {
        here.hidden = false;
        const placed = here.querySelector('video[data-mh-scan-video]');
        if (video === null && placed instanceof HTMLVideoElement) {
            video = placed.ownerDocument === document && !(dialog instanceof HTMLDialogElement && dialog.contains(placed))
                ? placed
                : ownVideo(placed);
        }
        if (placed instanceof HTMLVideoElement && video !== null && placed !== video) {
            placed.replaceWith(video);
        }
        showView();
        if (stream !== null && video !== null && video.paused) {
            video.play().catch(() => {
                // The picture shows once the browser plays it again.
            });
        }
    };

    /**
     * Once the parts of the page are redrawn: where the panel was among them, put the camera's video
     * back into its view, show the panel and its view as they stood, and count a scan on its way as
     * answered.
     *
     * @param {Event} event The event mh:parts, with the ids of the parts redrawn.
     */
    const redrawn = (event) => {
        const ids = event instanceof CustomEvent && event.detail && Array.isArray(event.detail.ids) ? event.detail.ids : [];
        const here = panel();
        if (!cameras || here === null || !ids.some((id) => document.getElementById(id)?.contains(here))) {
            return;
        }
        placeVideo(here);
        answered();
    };

    /**
     * Once the modal shows a page: where it holds the panel, show it and open the camera at once, or, where
     * the camera serves it already (the page drawn again after a scan), keep it and count the scan as
     * answered; where it holds none, stop a camera that served the modal.
     */
    const shownInModal = () => {
        const here = panel();
        if (here === null || !(dialog instanceof HTMLDialogElement) || !dialog.contains(here)) {
            if (inModal) {
                inModal = false;
                close();
            }
            return;
        }
        placeVideo(here);
        if (!cameras || video === null) {
            sayNoCamera();
            return;
        }
        if (inModal && viewOpen) {
            answered();
            return;
        }
        inModal = true;
        open();
    };

    /** Once the modal closes, stop a camera that served it. */
    const closedModal = () => {
        if (inModal) {
            inModal = false;
            close();
        }
    };

    document.addEventListener('click', (event) => {
        const pressed = event.target instanceof Element ? event.target.closest('button[aria-controls]') : null;
        if (pressed === null || pressed !== button()) {
            return;
        }
        if (viewOpen) {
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

    // Released sooner where the panel asks: once its form is sent, and after its idle seconds.
    document.addEventListener('submit', (event) => {
        if (event.target === form() && panel()?.hasAttribute('data-mh-scan-close-on-send') && viewOpen) {
            window.setTimeout(close, 0);
        }
    }, true);
    let idleTimer = 0;
    const idleSeconds = () => Number(panel()?.getAttribute('data-mh-scan-idle') || 0);
    const waitIdle = () => {
        window.clearTimeout(idleTimer);
        const seconds = idleSeconds();
        if (seconds > 0 && viewOpen) {
            idleTimer = window.setTimeout(() => {
                if (viewOpen) {
                    close();
                }
            }, seconds * 1000);
        }
    };
    ['keydown', 'pointerdown', 'input', 'wheel'].forEach((type) => {
        document.addEventListener(type, () => window.setTimeout(waitIdle, 0), { capture: true, passive: true });
    });
    document.addEventListener('mh:parts', redrawn);
    document.addEventListener('mh:modal-shown', shownInModal);
    document.addEventListener('mh:modal-closed', closedModal);
    if (atLoad && cameras) {
        drawn.hidden = false;
    }
})();
