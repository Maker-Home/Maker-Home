// The script of the kit's one picture field (<x-field type="file" :picture=...>, App\Enums\PictureField,
// docs/design.md MEM-13, D296), which every page loads, so a picture field works on a page of its own and
// in the modal alike, a row added to a field of several pictures among them. A picture field is a file
// field marked data-mh-picture, with the largest picture the API takes for it, its bytes
// (data-mh-picture-bytes) and its longest side in pixels (data-mh-picture-side). The form works without
// this file: its field chooses a file, which is sent as it was chosen.
//
// A picture chosen in such a field that is longer than LONGEST_SIDE on its longer side, or larger in
// bytes than the field's limit, is made smaller here before it is sent, so a phone's photo is never kept
// and shown at the size the camera made it: it is drawn upright, as the phone recorded it, on a canvas at
// most LONGEST_SIDE pixels on its longer side (and never more than the field's own), and put back into
// the field as a JPEG at QUALITY, so the form sends it exactly as it sends a file chosen there, in place
// or not. A field marked data-mh-picture-reencode draws every picture again so, whatever its size, and so
// sends none with the metadata its camera wrote, such as where it was taken. Elsewhere a picture within both is left as it is, and so is a file that is no picture, or one the browser cannot draw (an old browser, a type it
// cannot read): the original is sent, and the server's own answer stands, since the server still measures
// and refuses. A press of the form while a picture is being made smaller waits for it, and is then sent.
// A file field that is no picture field (a document's file, a signature's scan) is never touched.
//
// Taking a picture with the device's camera, on every picture field. Where the browser can take a
// picture, this shows the field's part marked data-mh-camera, Take a picture. On a phone (a coarse
// pointer) its button opens the phone's own camera, through a file field that asks for the camera the
// field names (its capture, user or environment). On a computer it asks the browser for that camera,
// shows what the camera sees, and Capture takes a still. Either way the picture is drawn on the page, the
// preview, at most LONGEST_SIDE pixels on its longer side, and put into the form's file field as a JPEG,
// so the form sends it exactly as it sends a file chosen there. Retake takes another, and choosing a file
// instead puts that in its place.
//
// A browser or a person that refuses the camera is told so in one sentence and keeps the field. The
// camera is stopped as soon as a still is taken, on Cancel, when the field leaves the page (the modal
// closes, its row is removed) and when the page is left. Nothing is kept anywhere: the picture is only in
// the form's field, and on a canvas while it is drawn, until the form is sent or the page is left; nothing
// of it is written to the browser's storage or the console, and this file talks to no address at all.
'use strict';

(() => {
    /** The most pixels on the longer side of a picture taken, or of one made smaller. */
    const LONGEST_SIDE = 1600;

    /** The quality of the JPEG a picture taken, or made smaller, is sent as, from 0 to 1. */
    const QUALITY = 0.9;

    /** A picture field: a file field with the API's limits for the picture it takes. */
    const PICTURE_FIELD = 'input[type="file"][data-mh-picture]';

    /** The name the picture is sent under, as a chosen file is sent under its own. */
    const FILE_NAME = 'photo.jpg';

    /** What the person reads when the camera cannot be opened. */
    const REFUSED = 'The camera could not be opened. You can choose a file instead.';

    /** What the person reads when a picture cannot be read. */
    const UNREADABLE = 'That picture could not be read. You can choose a file instead.';

    /** What the person reads once a picture is ready to send. */
    const READY = 'Your picture is ready to send. You can retake it.';

    /** The parts set up, each with a function that stops its camera. */
    const parts = new Map();

    /**
     * Whether the browser lets a script put a file into a file field.
     *
     * @returns {boolean}
     */
    function canHandOver() {
        try {
            return typeof DataTransfer === 'function' && new DataTransfer().items !== undefined && typeof File === 'function';
        } catch {
            return false;
        }
    }

    /**
     * The most pixels on the longer side a picture for a field is drawn at: LONGEST_SIDE, and never more
     * than the field's own limit.
     *
     * @param {HTMLInputElement} field The picture field.
     * @returns {number}
     */
    function longestFor(field) {
        const side = Number(field.dataset.mhPictureSide);
        return side > 0 ? Math.min(LONGEST_SIDE, side) : LONGEST_SIDE;
    }

    /** The work under way on each picture field, a picture being made smaller, which a press waits for. */
    const working = new WeakMap();

    /** The file last chosen in each picture field, so a picture made smaller never replaces a later choice. */
    const chosen = new WeakMap();

    /** The forms whose press waits for that work, so a second press is not sent twice. */
    const waiting = new WeakSet();

    /**
     * The name a picture made smaller is sent under: the chosen file's own, as a JPEG.
     *
     * @param {string} name The chosen file's name.
     * @returns {string}
     */
    function jpegName(name) {
        const stem = name.replace(/\.[^.]*$/, '');
        return (stem || 'picture') + '.jpg';
    }

    /**
     * Draw a picture at most a number of pixels on its longer side, as a JPEG; null where the browser
     * cannot. The canvas is emptied once the JPEG is made, so nothing of the picture is left on it.
     *
     * @param {ImageBitmap} bitmap The picture, upright.
     * @param {number} longest The most pixels on the longer side.
     * @returns {Promise<Blob|null>}
     */
    function smaller(bitmap, longest) {
        return new Promise((resolve) => {
            const canvas = document.createElement('canvas');
            const scale = Math.min(1, longest / Math.max(bitmap.width, bitmap.height));
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            const context = canvas.getContext('2d');
            if (!context || typeof canvas.toBlob !== 'function') {
                resolve(null);
                return;
            }
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            canvas.toBlob((blob) => {
                canvas.width = 0;
                canvas.height = 0;
                resolve(blob);
            }, 'image/jpeg', QUALITY);
        });
    }

    /**
     * Make the picture chosen in a picture field smaller where it is longer than it is drawn at or
     * larger in bytes than the field's limit, and put the smaller one in its place. Where it is within both, is no picture, or cannot be drawn, the
     * field keeps the file as it was chosen.
     *
     * @param {HTMLInputElement} field The picture field.
     * @param {File} file The file chosen in it.
     * @returns {Promise<void>}
     */
    async function shrink(field, file) {
        let bitmap;
        try {
            bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        } catch {
            return;
        }
        try {
            const bytes = Number(field.dataset.mhPictureBytes);
            const over = 'mhPictureReencode' in field.dataset || (bytes > 0 && file.size > bytes) || Math.max(bitmap.width, bitmap.height) > longestFor(field);
            if (!over) {
                return;
            }
            const blob = await smaller(bitmap, longestFor(field));
            if (!blob || chosen.get(field) !== file) {
                return;
            }
            const files = new DataTransfer();
            files.items.add(new File([blob], jpegName(file.name), { type: 'image/jpeg' }));
            field.files = files.files;
        } catch {
            // The browser could not draw it: the file is sent as it was chosen.
        } finally {
            bitmap.close();
        }
    }

    // A picture chosen in a picture field, on this page or in the modal, is made smaller where it is
    // longer than it is drawn at or larger in bytes than the field's limit. A file put into the field by this script fires no change.
    document.addEventListener('change', (event) => {
        const field = event.target;
        if (!(field instanceof HTMLInputElement) || !field.matches(PICTURE_FIELD) || !canHandOver() || typeof createImageBitmap !== 'function') {
            return;
        }
        const file = field.files && field.files[0];
        chosen.delete(field);
        if (!file || !file.type.startsWith('image/')) {
            return;
        }
        chosen.set(field, file);
        const work = shrink(field, file);
        working.set(field, work);
        work.finally(() => {
            if (working.get(field) === work) {
                working.delete(field);
            }
        });
    });

    // A press of a form whose picture is still being made smaller waits for it, and is then sent as the
    // press would have been. It is taken on the window as it is captured, before every other script that
    // sends a form, so none of them sends it first.
    window.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        const work = Array.from(form.querySelectorAll(PICTURE_FIELD)).map((field) => working.get(field)).filter((job) => job !== undefined);
        if (work.length === 0 && !waiting.has(form)) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        if (waiting.has(form)) {
            return;
        }
        waiting.add(form);
        const submitter = event.submitter instanceof HTMLElement && event.submitter.closest('form') === form ? event.submitter : undefined;
        Promise.allSettled(work).then(() => {
            waiting.delete(form);
            if (!form.isConnected) {
                return;
            }
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter);
            } else {
                form.submit();
            }
        });
    }, true);

    /**
     * Set up one part of a form that takes a picture, once, and show it where the browser can take one.
     *
     * @param {HTMLElement} part The part marked data-mh-camera.
     */
    function setUp(part) {
        if (parts.has(part)) {
            return;
        }
        const field = document.getElementById(part.dataset.mhCamera || '');
        const start = part.querySelector('[data-mh-camera-start]');
        const shot = part.querySelector('[data-mh-camera-shot]');
        const live = part.querySelector('[data-mh-camera-live]');
        const video = part.querySelector('[data-mh-camera-video]');
        const capture = part.querySelector('[data-mh-camera-capture]');
        const cancel = part.querySelector('[data-mh-camera-cancel]');
        const taken = part.querySelector('[data-mh-camera-taken]');
        const picture = part.querySelector('[data-mh-camera-picture]');
        const retake = part.querySelector('[data-mh-camera-retake]');
        const status = part.querySelector('[data-mh-camera-status]');
        if (!(field instanceof HTMLInputElement) || !start || !(shot instanceof HTMLInputElement) || !live || !(video instanceof HTMLVideoElement)
            || !capture || !cancel || !taken || !(picture instanceof HTMLCanvasElement) || !retake || !status) {
            return;
        }
        const phone = typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches;
        const webcam = !phone && !!(navigator.mediaDevices && typeof navigator.mediaDevices.getUserMedia === 'function');
        const drawsFile = typeof createImageBitmap === 'function';
        if (!canHandOver() || typeof picture.toBlob !== 'function' || !(webcam || (phone && drawsFile))) {
            return;
        }
        const facing = shot.getAttribute('capture') === 'environment' ? 'environment' : 'user';
        let stream = null;

        /** Stop the camera, where it is on. */
        const stop = () => {
            if (stream !== null) {
                stream.getTracks().forEach((track) => track.stop());
                stream = null;
            }
            video.srcObject = null;
            live.hidden = true;
        };
        parts.set(part, stop);

        /**
         * Say one sentence, or nothing.
         *
         * @param {string} words The sentence.
         */
        const say = (words) => {
            status.textContent = words;
        };

        /** Show the button that starts again, and nothing taken. */
        const reset = () => {
            stop();
            taken.hidden = true;
            start.hidden = false;
        };

        /** Ask for the computer's camera and show what it sees. */
        const openCamera = async () => {
            say('');
            taken.hidden = true;
            start.hidden = true;
            try {
                stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: facing }, audio: false });
                if (!part.isConnected) {
                    stop();
                    return;
                }
                video.srcObject = stream;
                live.hidden = false;
                await video.play();
                capture.focus();
            } catch {
                reset();
                say(REFUSED);
            }
        };

        /** Take a picture, by the phone's camera or the computer's. */
        const take = () => {
            if (webcam) {
                openCamera();
            } else {
                shot.click();
            }
        };

        /**
         * Draw a picture on the page, scaled down to fit, and put it into the form's field.
         *
         * @param {CanvasImageSource} source What to draw.
         * @param {number} width Its width in pixels.
         * @param {number} height Its height in pixels.
         * @returns {Promise<void>}
         */
        const keep = (source, width, height) => new Promise((resolve) => {
            const scale = Math.min(1, longestFor(field) / Math.max(width, height));
            picture.width = Math.max(1, Math.round(width * scale));
            picture.height = Math.max(1, Math.round(height * scale));
            const context = picture.getContext('2d');
            if (!context) {
                say(UNREADABLE);
                resolve();
                return;
            }
            context.drawImage(source, 0, 0, picture.width, picture.height);
            picture.toBlob((blob) => {
                if (!blob) {
                    reset();
                    say(UNREADABLE);
                    resolve();
                    return;
                }
                const files = new DataTransfer();
                files.items.add(new File([blob], FILE_NAME, { type: 'image/jpeg' }));
                field.files = files.files;
                chosen.delete(field);
                start.hidden = true;
                taken.hidden = false;
                say(READY);
                retake.focus();
                resolve();
            }, 'image/jpeg', QUALITY);
        });

        start.addEventListener('click', take);
        retake.addEventListener('click', () => {
            field.value = '';
            reset();
            take();
        });
        cancel.addEventListener('click', () => {
            reset();
            start.focus();
        });
        capture.addEventListener('click', async () => {
            if (stream === null || video.videoWidth === 0) {
                return;
            }
            const width = video.videoWidth;
            const height = video.videoHeight;
            await keep(video, width, height);
            stop();
        });
        shot.addEventListener('change', async () => {
            const file = shot.files && shot.files[0];
            shot.value = '';
            if (!file) {
                return;
            }
            try {
                const bitmap = await createImageBitmap(file);
                await keep(bitmap, bitmap.width, bitmap.height);
                bitmap.close();
            } catch {
                reset();
                say(UNREADABLE);
            }
        });
        // A file chosen in the field takes the place of a picture taken.
        field.addEventListener('change', () => {
            reset();
            say('');
        });
        part.hidden = false;
    }

    /** Set up every such part on the page now, and stop the camera of any that has left it. */
    const scan = () => {
        document.querySelectorAll('[data-mh-camera]').forEach(setUp);
        parts.forEach((stop, part) => {
            if (!part.isConnected) {
                stop();
                parts.delete(part);
            }
        });
    };

    scan();
    new MutationObserver(scan).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('pagehide', () => parts.forEach((stop) => stop()));
})();
