// Taking a profile photo with the device's camera (docs/design.md MEM-13, D296), on the photo's form,
// whether it is a page of its own or shown in the modal over the profile. The form works without this
// file: its field chooses a file. Where the browser can take a picture, this shows the form's part marked
// data-mh-camera. On a phone (a coarse pointer) its button opens the phone's own camera, through a file
// field that asks for it. On a computer it asks the browser for the camera, shows what the camera sees,
// and Capture takes a still. Either way the picture is drawn on the page, at most MAX_SIDE pixels on its
// longer side, and put into the form's file field as a JPEG, so the form sends it exactly as it sends a
// file chosen there. Retake takes another, and choosing a file instead puts that in its place.
//
// A browser or a person that refuses the camera is told so in one sentence and keeps the field. The
// camera is stopped as soon as a still is taken, on Cancel, when the form leaves the page (the modal
// closes) and when the page is left. Nothing is kept anywhere: the picture is only in the form's field
// until the form is sent or the page is left, and this file talks to no address at all.
'use strict';

(() => {
    /** The most pixels on the longer side of a picture taken. */
    const MAX_SIDE = 1600;

    /** The quality of the JPEG a picture is sent as, from 0 to 1. */
    const QUALITY = 0.9;

    /** The name the picture is sent under, as a chosen file is sent under its own. */
    const FILE_NAME = 'photo.jpg';

    /** What the person reads when the camera cannot be opened. */
    const REFUSED = 'The camera could not be opened. You can choose a file instead.';

    /** What the person reads when a picture cannot be read. */
    const UNREADABLE = 'That picture could not be read. You can choose a file instead.';

    /** What the person reads once a picture is ready to send. */
    const READY = 'Your picture is ready. Save the photo to keep it, or retake it.';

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
                stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false });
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
            const scale = Math.min(1, MAX_SIDE / Math.max(width, height));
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
