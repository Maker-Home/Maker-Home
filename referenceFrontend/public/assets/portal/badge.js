// The member's badge on the phone (docs/design.md section 10.3, ACC-5, ACC-26, ACC-28, POR-4, POR-5, D99;
// docs/codingStandards.md, JavaScript). A plain file with no build step, loaded from the frontend's own
// origin by every signed-in page of the portal and by the badge page.
//
// What the phone keeps. One record in the browser's own database (IndexedDB `mhBadge`, store `badge`,
// key `phone`): the Ed25519 private key, made by the browser's own cryptography as not extractable, so no
// script, this one included, can read it, only ask it to sign; the public key in base64url; the person's
// and the enrollment's ids; the person's name, for the badge page; the clock's correction; the last
// moment a code was made; and whether the enrollment was revoked or refused at the cap. A sign-out
// deletes the record (public/assets/signOut.js).
//
// On a page of the portal (data-mh-badge="portal"), at a phone's width (under 62rem, where the badge
// button and tile are shown), a browser that holds no key for the signed-in person makes one and enrolls
// it at once, asking nothing, so the first tap on the badge already works with no network. The public key
// goes to the frontend's own route, which calls enrollBadge; no script calls the API. A key whose
// enrolling failed is enrolled again on the next page, with the same key. A key that belongs to someone
// else is forgotten first. A revoked phone, or one refused at the cap, is never enrolled again here: the
// badge page offers that. On the Sign-in and security page it marks this phone's row, and a Revoke of this
// phone forgets the key before the form is sent; it marks the row again when the list is redrawn in place.
//
// On the badge page (data-mh-badge="page"), which is generic and kept by the service worker, it draws the
// code: every 8 seconds, and whenever the page is shown again, it signs `personId|enrollmentId|issuedAt`
// with the key and draws `mb.v1.<payload>.<signature>` (each part base64url with no padding) as a QR code
// of one SVG path, built with DOM methods. `issuedAt` is the phone's clock in seconds, corrected by the
// frontend's clock, and is always later than the last code's. A hidden page clears the code. While the
// code is shown it asks the screen to stay awake, and on an iPhone whose browser has not added the site to
// the home screen it says to, since that browser keeps the key only seven days otherwise. With the network it reads the frontend's time and
// corrects the phone's clock, and asks whether the enrollment still stands. A browser with no key yet is
// set up there and then, and one that cannot make the key is told so. Close goes back to the page the
// badge was opened from, which the browser shows at once from its history; a badge page opened with no
// page of this origin before it follows Close's own link, the portal's home.
//
// On a page of the portal or of the admin area (data-mh-badge="portal" or "dialog"), the badge button and
// the badge tile open the badge's dialog over the page, full screen, and the code is drawn there just as
// on the badge page. Close, Escape and Back close it, and the person is where they were.
'use strict';

(() => {
    /** The browser's database, its store and the one record's key. */
    const DATABASE = 'mhBadge';
    const STORE = 'badge';
    const RECORD = 'phone';

    /** What every code of this version begins with. */
    const PREFIX = 'mb.v1.';

    /** How long each code is shown, in milliseconds. */
    const TURN = 8000;

    /** How far the phone's clock may be off before the page says so, in milliseconds. */
    const CLOCK_WARNING = 5000;

    /** The longest a reading of the frontend's time may take to be trusted, in milliseconds. */
    const CLOCK_ROUND_TRIP = 4000;

    /** How many modules of white the drawing holds around the code, inside the white panel. */
    const MARGIN = 2;

    /** The width from which the badge button and tile are hidden. */
    const WIDE = '(min-width: 62rem)';

    /** The name of the lock that keeps two pages from making two keys at once. */
    const LOCK = 'mhBadge';

    const SVG = 'http://www.w3.org/2000/svg';

    /**
     * Bytes in base64url with no padding.
     *
     * @param {Uint8Array} bytes The bytes.
     * @returns {string}
     */
    const base64url = (bytes) => {
        let binary = '';
        for (const byte of bytes) {
            binary += String.fromCharCode(byte);
        }
        return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    };

    /**
     * The payload a code signs.
     *
     * @param {string} personId The person's public id.
     * @param {string} enrollmentId The enrollment's public id.
     * @param {number} issuedAt The moment, in whole seconds since the epoch.
     * @returns {string}
     */
    const payloadOf = (personId, enrollmentId, issuedAt) => personId + '|' + enrollmentId + '|' + issuedAt;

    /**
     * The text of a code, from its payload and its signature.
     *
     * @param {string} payload The payload.
     * @param {Uint8Array} signature The 64 bytes of its signature.
     * @returns {string}
     */
    const textOf = (payload, signature) => PREFIX + base64url(new TextEncoder().encode(payload)) + '.' + base64url(signature);

    /**
     * The moment the next code names: the corrected clock in whole seconds, and never the last code's or
     * earlier, since the server takes each moment once.
     *
     * @param {number} now The phone's clock, in milliseconds.
     * @param {number} correction What to add to it to read the frontend's clock, in milliseconds.
     * @param {number} last The moment of the last code made, in seconds; 0 for none.
     * @returns {number}
     */
    const issuedAtOf = (now, correction, last) => Math.max(Math.floor((now + correction) / 1000), last + 1);

    /**
     * The correction of the phone's clock from one reading of the frontend's: its time less the phone's
     * at the middle of the round trip.
     *
     * @param {number} sentAt The phone's clock as the request left, in milliseconds.
     * @param {number} answeredAt The phone's clock as the answer came, in milliseconds.
     * @param {number} frontendNow The frontend's clock in its answer, in milliseconds.
     * @returns {number} Milliseconds to add to the phone's clock.
     */
    const correctionOf = (sentAt, answeredAt, frontendNow) => Math.round(frontendNow - (sentAt + answeredAt) / 2);

    /**
     * The line that says when the next code comes.
     *
     * @param {number} drawnAt When the code shown was drawn, by the phone's clock, in milliseconds.
     * @param {number} now The phone's clock, in milliseconds.
     * @returns {string}
     */
    const turnOf = (drawnAt, now) => {
        const seconds = Math.max(1, Math.ceil((drawnAt + TURN - now) / 1000));
        return seconds === 1 ? 'New code in 1 second' : 'New code in ' + seconds + ' seconds';
    };

    /**
     * The path of a QR code's dark modules, one rectangle for each run of them along a row, with the
     * margin around them.
     *
     * @param {number} count The modules along a side.
     * @param {function(number, number): boolean} isDark Whether the module at a row and a column is dark.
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
     * Open the database, making its one store the first time.
     *
     * @returns {Promise<IDBDatabase>}
     */
    const openDatabase = () => new Promise((resolve, reject) => {
        const request = window.indexedDB.open(DATABASE, 1);
        request.onupgradeneeded = () => {
            request.result.createObjectStore(STORE);
        };
        request.onsuccess = () => {
            const database = request.result;
            database.onversionchange = () => database.close();
            resolve(database);
        };
        request.onerror = () => reject(request.error);
        request.onblocked = () => reject(new Error('The badge\'s database is held by another page.'));
    });

    /**
     * Run one request on the store, in a transaction of its own, and close the database after.
     *
     * @param {IDBTransactionMode} mode `readonly` or `readwrite`.
     * @param {function(IDBObjectStore): IDBRequest} work The request.
     * @returns {Promise<*>} What the request gave.
     */
    const onStore = async (mode, work) => {
        const database = await openDatabase();
        try {
            return await new Promise((resolve, reject) => {
                const transaction = database.transaction(STORE, mode);
                const request = work(transaction.objectStore(STORE));
                transaction.oncomplete = () => resolve(request.result);
                transaction.onerror = () => reject(transaction.error);
                transaction.onabort = () => reject(transaction.error);
            });
        } finally {
            database.close();
        }
    };

    /**
     * The phone's record.
     *
     * @returns {Promise<?Object>} Null where there is none or the database cannot be read.
     */
    const read = async () => {
        try {
            const record = await onStore('readonly', (store) => store.get(RECORD));
            return record !== undefined && record !== null && typeof record === 'object' ? record : null;
        } catch (refused) {
            return null;
        }
    };

    /**
     * Keep the phone's record.
     *
     * @param {Object} record The record.
     * @returns {Promise<boolean>} Whether it was kept.
     */
    const write = async (record) => {
        try {
            await onStore('readwrite', (store) => store.put(record, RECORD));
            return true;
        } catch (refused) {
            return false;
        }
    };

    /**
     * Forget the phone's record, its key with it.
     *
     * @returns {Promise<void>}
     */
    const forget = async () => {
        try {
            await onStore('readwrite', (store) => store.delete(RECORD));
        } catch (refused) {
            // Nothing could be read, so nothing is kept.
        }
    };

    /**
     * Run work while no other page of this browser runs it, where the browser has locks.
     *
     * @param {function(): Promise<*>} work The work.
     * @returns {Promise<*>}
     */
    const exclusively = (work) => (navigator.locks && typeof navigator.locks.request === 'function' ? navigator.locks.request(LOCK, work) : work());

    /**
     * Whether the browser may hold a badge at all: a secure page, its own cryptography and its database.
     * Whether it can make an Ed25519 key is known only by trying.
     *
     * @returns {boolean}
     */
    const mayHoldABadge = () => window.isSecureContext === true && typeof window.crypto === 'object' && typeof window.crypto.subtle === 'object' && 'indexedDB' in window;

    /**
     * A new record with a new key pair, the private key not extractable.
     *
     * @param {?string} personId Whose it is; null where the page does not know yet.
     * @param {string} name The person's name; empty where the page does not know it.
     * @returns {Promise<?Object>} Null where the browser cannot make the key.
     */
    const newRecord = async (personId, name) => {
        try {
            const pair = await window.crypto.subtle.generateKey({ name: 'Ed25519' }, false, ['sign', 'verify']);
            const publicKey = base64url(new Uint8Array(await window.crypto.subtle.exportKey('raw', pair.publicKey)));
            return { privateKey: pair.privateKey, publicKey, personId, name, enrollmentId: null, revoked: false, limitReached: false, correction: 0, lastIssuedAt: 0 };
        } catch (cannot) {
            return null;
        }
    };

    /**
     * Enroll the record's key through the frontend, and keep what it answered.
     *
     * The answer is one of: `enrolled`; `limit`, the person has the most phones allowed; `signedOut`, the
     * frontend sent the request to sign in; `offline`, no answer came; `failed`, with the frontend's
     * sentence for the person. A key already enrolled under no answer this phone kept is forgotten, and
     * a new one is made the next time.
     *
     * @param {Object} record The record, whose key is not enrolled yet.
     * @param {string} address The frontend's route that enrolls.
     * @returns {Promise<{outcome: string, message: string}>}
     */
    const enroll = async (record, address) => {
        let answer;
        try {
            answer = await window.fetch(address, {
                method: 'POST',
                credentials: 'same-origin',
                redirect: 'manual',
                cache: 'no-store',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ publicKey: record.publicKey }),
            });
        } catch (unreached) {
            return { outcome: 'offline', message: '' };
        }
        if (answer.type === 'opaqueredirect' || answer.status === 401 || answer.status === 419) {
            return { outcome: 'signedOut', message: '' };
        }
        let body = null;
        try {
            body = await answer.json();
        } catch (unreadable) {
            body = null;
        }
        if (answer.status === 201 && body !== null && typeof body.enrollmentId === 'string' && typeof body.personId === 'string') {
            record.enrollmentId = body.enrollmentId;
            record.personId = body.personId;
            record.name = typeof body.name === 'string' ? body.name : record.name;
            record.limitReached = false;
            await write(record);
            return { outcome: 'enrolled', message: '' };
        }
        const refused = body !== null && typeof body.refused === 'string' ? body.refused : '';
        if (refused === 'badgeEnrollmentLimitReached') {
            record.limitReached = true;
            await write(record);
            return { outcome: 'limit', message: '' };
        }
        if (refused === 'publicKeyTaken') {
            await forget();
        }
        return { outcome: 'failed', message: body !== null && typeof body.message === 'string' ? body.message : '' };
    };

    /**
     * Sign a payload with the record's key.
     *
     * @param {Object} record The record.
     * @param {string} payload The payload.
     * @returns {Promise<Uint8Array>} The 64 bytes of the signature.
     */
    const sign = async (record, payload) => new Uint8Array(await window.crypto.subtle.sign({ name: 'Ed25519' }, record.privateKey, new TextEncoder().encode(payload)));

    /**
     * Mark a record revoked: its key is dropped, and nothing enrolls this phone again but the badge page's
     * Set up this phone again.
     *
     * @param {Object} record The record.
     * @returns {Promise<void>}
     */
    const markRevoked = async (record) => {
        delete record.privateKey;
        record.revoked = true;
        await write(record);
    };

    /**
     * Mark this phone's row among the phones the page draws now.
     */
    const markThisPhone = () => {
        const rows = document.querySelectorAll('[data-mh-badge-enrollment]');
        read().then((record) => {
            if (record === null || record.revoked === true || typeof record.enrollmentId !== 'string') {
                return;
            }
            for (const row of rows) {
                const mark = row.querySelector('[data-mh-this-phone]');
                if (row.getAttribute('data-mh-badge-enrollment') === record.enrollmentId && mark !== null) {
                    mark.hidden = false;
                }
            }
        });
    };

    /**
     * On the Sign-in and security page: mark this phone's row, again each time the list is redrawn in
     * place (the event mh:parts, as its pager draws another page), and forget this phone's key as its
     * Revoke is sent. Any Revoke there also lets the next page try a key the cap refused again.
     */
    const watchThePhonesList = () => {
        if (document.querySelectorAll('[data-mh-badge-enrollment]').length === 0) {
            return;
        }
        markThisPhone();
        document.addEventListener('mh:parts', markThisPhone);
        const released = new WeakSet();
        // The capture phase runs before the script that sends every form once (assets/sendOnce.js), which
        // leaves alone a sending this one holds back.
        document.addEventListener('submit', (event) => {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-mh-badge-revoke') || released.has(form) || event.defaultPrevented) {
                return;
            }
            event.preventDefault();
            const submitter = event.submitter instanceof HTMLElement && event.submitter.form === form ? event.submitter : null;
            const revoked = form.getAttribute('data-mh-badge-revoke');
            exclusively(async () => {
                const record = await read();
                if (record === null) {
                    return;
                }
                if (record.enrollmentId === revoked) {
                    await markRevoked(record);
                } else if (record.limitReached === true) {
                    record.limitReached = false;
                    await write(record);
                }
            }).finally(() => {
                released.add(form);
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(submitter);
                } else {
                    form.submit();
                }
            });
        }, true);
    };

    /**
     * On a page of the portal: enroll this phone quietly the first time, at a phone's width.
     *
     * @param {HTMLScriptElement} script This script's element, which carries the person and the address.
     * @returns {Promise<void>}
     */
    const onPortalPage = async (script) => {
        watchThePhonesList();
        const personId = script.getAttribute('data-person-id') || '';
        const name = script.getAttribute('data-person-name') || '';
        const address = script.getAttribute('data-enroll-address') || '';
        if (personId === '' || address === '' || window.matchMedia(WIDE).matches || !mayHoldABadge()) {
            return;
        }
        await exclusively(async () => {
            let record = await read();
            if (record !== null && record.personId !== null && record.personId !== personId) {
                await forget();
                record = null;
            }
            if (record === null) {
                record = await newRecord(personId, name);
                if (record === null || !(await write(record))) {
                    return;
                }
            } else if (record.personId !== personId || record.name !== name) {
                record.personId = personId;
                record.name = name;
                await write(record);
            }
            if (record.enrollmentId === null && record.revoked !== true && record.limitReached !== true) {
                await enroll(record, address);
            }
        });
    };

    /**
     * Draw the badge in one place, the badge page or the badge's dialog: set the phone up where it needs
     * it, and draw the code while the badge is in front.
     *
     * @param {Document|HTMLElement} root The badge page's document, or the dialog.
     * @param {Element} carrier The element that carries the addresses: this script's, or the dialog.
     * @param {() => boolean} inFront Whether the badge is in front: always on the badge page, and while
     *     the dialog is open.
     * @returns {?{begin: () => Promise<void>, shown: () => void, hidden: () => void}} What starts the
     *     badge, and what is told when it comes in front or leaves; null where its parts are missing.
     */
    const badgeIn = (root, carrier, inFront) => {
        const enrollAddress = carrier.getAttribute('data-enroll-address') || '';
        const enrollmentAddress = carrier.getAttribute('data-enrollment-address') || '';
        const timeAddress = carrier.getAttribute('data-time-address') || '';
        const panel = root.querySelector('[data-testid="badgeCode"]');
        const drawing = root.querySelector('.mh-badge__drawing');
        const turn = root.querySelector('[data-testid="badgeTurn"]');
        const heading = root.querySelector('[data-testid="badgeName"]');
        const notices = root.querySelectorAll('[data-mh-badge-notice]');
        const again = root.querySelector('[data-mh-badge-again]');
        const network = root.querySelector('[data-mh-badge-network]');
        const install = root.querySelector('[data-mh-badge-install]');
        if (panel === null || drawing === null || turn === null || heading === null) {
            return null;
        }

        /** Whether a code may be drawn now: the page is shown and the badge is in front on it. */
        const visible = () => document.visibilityState === 'visible' && inFront();

        let record = null;
        let shown = false;
        let drawnAt = 0;
        let nextCode = null;
        let countdown = null;
        let wakeLock = null;

        /**
         * Show one notice, or none, and the code's panel only where no notice but the clock's stands.
         *
         * @param {?string} which The notice's name; null for none.
         * @param {string} [message] A sentence the frontend gave, for `failed`.
         */
        const notice = (which, message = '') => {
            for (const element of notices) {
                const name = element.getAttribute('data-mh-badge-notice');
                if (name !== 'clock') {
                    element.hidden = name !== which;
                }
                const field = element.querySelector('[data-field="message"]');
                if (field !== null && name === which) {
                    field.textContent = message;
                }
            }
            panel.hidden = which !== null;
            turn.hidden = which !== null;
        };

        /**
         * Say how far off the phone's clock is, where it is more than a few seconds off.
         *
         * @param {number} correction The correction, in milliseconds.
         */
        const clockNotice = (correction) => {
            for (const element of notices) {
                if (element.getAttribute('data-mh-badge-notice') === 'clock') {
                    element.hidden = Math.abs(correction) <= CLOCK_WARNING;
                    const field = element.querySelector('[data-field="seconds"]');
                    if (field !== null) {
                        field.textContent = String(Math.round(Math.abs(correction) / 1000));
                    }
                }
            }
        };

        /** Say the phone is offline, only while the browser reports no network and a code is shown. */
        const networkNotice = () => {
            if (network !== null) {
                network.hidden = !(shown && navigator.onLine === false);
            }
        };

        /**
         * Say to add the site to the home screen, only while a code is shown on an iPhone whose browser has
         * not: only that browser has `navigator.standalone`, false until the site is added, and it forgets
         * the key after seven days of not opening the site unless the site is added (POR-4).
         */
        const installNotice = () => {
            if (install !== null) {
                install.hidden = !(shown && navigator.standalone === false);
            }
        };

        /** Stop drawing codes, and clear the one shown. */
        const stop = () => {
            window.clearTimeout(nextCode);
            window.clearInterval(countdown);
            nextCode = null;
            countdown = null;
            drawing.replaceChildren();
            turn.textContent = '';
            if (wakeLock !== null) {
                wakeLock.release().catch(() => {});
                wakeLock = null;
            }
        };

        /**
         * Draw a code's text as a QR code: one SVG path, black on a white square, at error correction L.
         *
         * @param {string} text The code's text.
         */
        const draw = (text) => {
            const code = window.qrcode(0, 'L');
            code.addData(text, 'Byte');
            code.make();
            const count = code.getModuleCount();
            const side = String(count + 2 * MARGIN);
            const svg = document.createElementNS(SVG, 'svg');
            svg.setAttribute('viewBox', '0 0 ' + side + ' ' + side);
            svg.setAttribute('shape-rendering', 'crispEdges');
            svg.setAttribute('focusable', 'false');
            svg.setAttribute('data-modules', String(count));
            const ground = document.createElementNS(SVG, 'rect');
            ground.setAttribute('width', side);
            ground.setAttribute('height', side);
            ground.setAttribute('fill', '#fff');
            const path = document.createElementNS(SVG, 'path');
            path.setAttribute('d', pathOf(count, (row, column) => code.isDark(row, column)));
            path.setAttribute('fill', '#000');
            svg.append(ground, path);
            drawing.replaceChildren(svg);
        };

        /** Keep the screen awake while the code is shown, where the browser allows it. */
        const keepAwake = () => {
            if (wakeLock !== null || !('wakeLock' in navigator)) {
                return;
            }
            navigator.wakeLock.request('screen').then((lock) => {
                if (!visible() || !shown) {
                    lock.release().catch(() => {});
                    return;
                }
                wakeLock = lock;
                lock.addEventListener('release', () => {
                    if (wakeLock === lock) {
                        wakeLock = null;
                    }
                });
            }).catch(() => {});
        };

        /** Make and draw the next code, and plan the one after it. */
        const showCode = async () => {
            window.clearTimeout(nextCode);
            const issuedAt = issuedAtOf(Date.now(), record.correction || 0, record.lastIssuedAt || 0);
            const payload = payloadOf(record.personId, record.enrollmentId, issuedAt);
            let signature;
            try {
                signature = await sign(record, payload);
            } catch (cannot) {
                stop();
                notice('failed');
                return;
            }
            if (!shown || !visible()) {
                return;
            }
            record.lastIssuedAt = issuedAt;
            write(record);
            draw(textOf(payload, signature));
            drawnAt = Date.now();
            turn.textContent = turnOf(drawnAt, drawnAt);
            nextCode = window.setTimeout(showCode, TURN);
        };

        /** Begin showing codes. */
        const start = () => {
            shown = true;
            notice(null);
            networkNotice();
            installNotice();
            heading.textContent = record.name || heading.textContent;
            if (visible()) {
                showCode();
                keepAwake();
            }
            window.clearInterval(countdown);
            countdown = window.setInterval(() => {
                if (drawnAt > 0 && nextCode !== null) {
                    turn.textContent = turnOf(drawnAt, Date.now());
                }
            }, 250);
        };

        /** Read the frontend's time and correct the phone's clock by it. */
        const correctClock = async () => {
            if (timeAddress === '') {
                return;
            }
            const sentAt = Date.now();
            let body;
            try {
                const answer = await window.fetch(timeAddress, { credentials: 'omit', cache: 'no-store' });
                body = answer.ok ? await answer.json() : null;
            } catch (unreached) {
                return;
            }
            const answeredAt = Date.now();
            if (body === null || typeof body.now !== 'number' || answeredAt - sentAt > CLOCK_ROUND_TRIP || record === null) {
                return;
            }
            record.correction = correctionOf(sentAt, answeredAt, body.now);
            await write(record);
            clockNotice(record.correction);
        };

        /** Ask the frontend whether this phone's enrollment still stands, where a person is signed in. */
        const checkEnrollment = async () => {
            if (enrollmentAddress === '' || record === null || typeof record.enrollmentId !== 'string') {
                return;
            }
            let body;
            try {
                const answer = await window.fetch(enrollmentAddress + '/' + encodeURIComponent(record.enrollmentId), {
                    credentials: 'same-origin', redirect: 'manual', cache: 'no-store', headers: { Accept: 'application/json' },
                });
                body = answer.ok ? await answer.json() : null;
            } catch (unreached) {
                return;
            }
            if (body === null || body.personId !== record.personId || body.enrolled !== false) {
                return;
            }
            shown = false;
            networkNotice();
            installNotice();
            stop();
            await markRevoked(record);
            notice('revoked');
        };

        /**
         * Set this phone up: make a key where there is none, and enroll it.
         *
         * @param {boolean} anew Whether a revoked phone is set up again, with a new key.
         */
        const setUp = async (anew) => {
            if (!mayHoldABadge()) {
                notice('unsupported');
                return;
            }
            notice('setUp');
            const done = await exclusively(async () => {
                let held = await read();
                if (held !== null && (held.revoked === true || anew)) {
                    await forget();
                    held = null;
                }
                if (held === null) {
                    held = await newRecord(null, '');
                    if (held === null) {
                        return { outcome: 'unsupported', message: '' };
                    }
                    if (!(await write(held))) {
                        return { outcome: 'failed', message: '' };
                    }
                }
                record = held;
                if (typeof held.enrollmentId === 'string') {
                    return { outcome: 'enrolled', message: '' };
                }
                return enroll(held, enrollAddress);
            });
            const noticeFor = { unsupported: 'unsupported', limit: 'limit', signedOut: 'signIn', offline: 'offline', failed: 'failed' };
            if (done.outcome === 'enrolled') {
                start();
                correctClock();
            } else {
                notice(noticeFor[done.outcome] || 'failed', done.message);
            }
        };

        /**
         * Ask the browser to keep this origin's storage, the phone's key with it, each time the badge
         * shows, since a browser may grant it on a later asking that it refused at the first.
         */
        const keepStorage = () => {
            if (navigator.storage && typeof navigator.storage.persist === 'function') {
                navigator.storage.persist().catch(() => {});
            }
        };

        /** Draw the code again, where it is shown, now that the badge is in front. */
        const shownAgain = () => {
            if (shown && visible()) {
                keepStorage();
                showCode();
                keepAwake();
            }
        };

        /** Clear the code and let the screen sleep, now that the badge has left the front. */
        const hidden = () => {
            window.clearTimeout(nextCode);
            nextCode = null;
            drawing.replaceChildren();
            turn.textContent = '';
            if (wakeLock !== null) {
                wakeLock.release().catch(() => {});
                wakeLock = null;
            }
        };

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                shownAgain();
            } else if (shown) {
                hidden();
            }
        });
        if (again !== null) {
            again.addEventListener('click', () => setUp(true));
        }
        window.addEventListener('online', networkNotice);
        window.addEventListener('offline', networkNotice);

        /** Read what the phone keeps, and show the code, or set the phone up. */
        const begin = async () => {
            keepStorage();
            record = mayHoldABadge() ? await read() : null;
            if (record !== null && record.revoked === true) {
                notice('revoked');
                return;
            }
            if (record !== null && typeof record.enrollmentId === 'string' && record.privateKey) {
                clockNotice(record.correction || 0);
                start();
                if (navigator.onLine !== false) {
                    correctClock();
                    checkEnrollment();
                }
                return;
            }
            await setUp(false);
        };

        return { begin, shown: shownAgain, hidden };
    };

    /**
     * On the badge page: draw the badge at once. Close goes back to the page the badge was opened from,
     * where the browser has one of this origin before it, and otherwise follows its own link.
     *
     * @param {HTMLScriptElement} script This script's element, which carries the addresses.
     */
    const onBadgePage = (script) => {
        const close = document.querySelector('[data-testid="badgeClose"]');
        if (close !== null) {
            close.addEventListener('click', (event) => {
                if (document.referrer !== '' && window.history.length > 1) {
                    event.preventDefault();
                    window.history.back();
                }
            });
        }
        const badge = badgeIn(document, script, () => true);
        if (badge !== null) {
            badge.begin();
        }
    };

    /**
     * On a page with the badge's dialog: a press of the badge button or the badge tile opens the dialog
     * over the page, and the badge is drawn in it, set up at the first opening. Opening adds one step to
     * the browser's history at the same address, so Back closes it, and Close and Escape take that step
     * back. Closing clears the code and lets the screen sleep; the person stays on the page.
     */
    const onBadgeDialog = () => {
        const dialog = document.querySelector('dialog[data-mh-badge-dialog]');
        if (!(dialog instanceof HTMLDialogElement) || typeof dialog.showModal !== 'function') {
            return;
        }
        const badge = badgeIn(dialog, dialog, () => dialog.open);
        if (badge === null) {
            return;
        }
        let begun = false;
        let stepped = false;

        /** Close the dialog as Back does: the step it added is taken back, and closing follows. */
        const leave = () => {
            if (stepped) {
                window.history.back();
            } else {
                dialog.close();
            }
        };

        document.addEventListener('click', (event) => {
            const opener = event.target instanceof Element ? event.target.closest('a.mh-badge-button, a.mh-badge-tile, a.mh-icon-tile--badge') : null;
            if (opener === null || dialog.open || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            event.preventDefault();
            dialog.showModal();
            window.history.pushState({ mhBadge: true }, '', window.location.href);
            stepped = true;
            if (begun) {
                badge.shown();
            } else {
                begun = true;
                badge.begin();
            }
        });
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            leave();
        });
        dialog.addEventListener('close', () => badge.hidden());
        const close = dialog.querySelector('[data-mh-badge-dialog-close]');
        if (close !== null) {
            close.addEventListener('click', leave);
        }
        window.addEventListener('popstate', () => {
            if (stepped) {
                stepped = false;
                dialog.close();
            }
        });
        window.addEventListener('pageshow', (event) => {
            if (event.persisted && dialog.open) {
                stepped = false;
                dialog.close();
            }
        });
    };

    const script = document.currentScript;
    if (!(script instanceof HTMLScriptElement)) {
        return;
    }
    const role = script.getAttribute('data-mh-badge');
    document.addEventListener('DOMContentLoaded', () => {
        if (role === 'page') {
            onBadgePage(script);
            return;
        }
        if (role === 'portal') {
            onPortalPage(script);
        }
        onBadgeDialog();
    });
})();
