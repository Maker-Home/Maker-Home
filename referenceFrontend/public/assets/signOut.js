// What a sign-out forgets on this device (docs/design.md POR-3, ACC-28; docs/codingStandards.md,
// JavaScript): the person's name and last known standing that the portal keeps in the browser's local
// storage for its offline page (public/assets/portal/portal.js, under the key below), and the phone's
// badge, its key with it, that the portal keeps in the browser's own database
// (public/assets/portal/badge.js). The page shell loads this file on every page, so a form marked
// data-mh-sign-out forgets them as it is sent from any face: the portal's menu, the public pages, the
// admin screens or a refusal's way out.
//
// The badge is forgotten before the form goes: the form is held back while the record is deleted, and
// the enrollment's id is added to it as the field badgeEnrollmentId, so the frontend revokes that
// enrollment before it ends the sign-in. It is then sent as it would have been. A database that does not
// answer within a few seconds does not keep the person from signing out. It loads nothing and talks to
// no address.
'use strict';

(() => {
    /** The key the portal keeps what it shows offline under. */
    const KEPT = 'mhPortalKept';

    /** The badge's database, its store and its one record's key (public/assets/portal/badge.js). */
    const BADGE_DATABASE = 'mhBadge';
    const BADGE_STORE = 'badge';
    const BADGE_RECORD = 'phone';

    /** The form's field that names the enrollment to revoke. */
    const FIELD = 'badgeEnrollmentId';

    /** The longest the form waits for the badge to be forgotten, in milliseconds. */
    const WAIT = 3000;

    /** The forms held back once and now let through. */
    const released = new WeakSet();

    /**
     * Delete the phone's badge, and answer the id of its enrollment where one stood.
     *
     * @returns {Promise<?string>} Null where there was none, or the database could not be read.
     */
    const forgetTheBadge = () => new Promise((resolve) => {
        let request;
        try {
            request = window.indexedDB.open(BADGE_DATABASE);
        } catch (refused) {
            resolve(null);
            return;
        }
        // A database that is not there is not made here.
        request.onupgradeneeded = () => request.transaction.abort();
        request.onerror = () => resolve(null);
        request.onblocked = () => resolve(null);
        request.onsuccess = () => {
            const database = request.result;
            let enrollmentId = null;
            try {
                const transaction = database.transaction(BADGE_STORE, 'readwrite');
                const store = transaction.objectStore(BADGE_STORE);
                const found = store.get(BADGE_RECORD);
                found.onsuccess = () => {
                    const record = found.result;
                    if (record && typeof record.enrollmentId === 'string' && record.revoked !== true) {
                        enrollmentId = record.enrollmentId;
                    }
                    store.delete(BADGE_RECORD);
                };
                transaction.oncomplete = () => {
                    database.close();
                    resolve(enrollmentId);
                };
                transaction.onerror = () => {
                    database.close();
                    resolve(null);
                };
            } catch (refused) {
                database.close();
                resolve(null);
            }
        };
    });

    // The capture phase runs before the script that sends every form once (assets/sendOnce.js), which
    // leaves alone a sending this one holds back.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-mh-sign-out')) {
            return;
        }
        try {
            window.localStorage.removeItem(KEPT);
        } catch (refused) {
            // Storage refused: nothing was kept.
        }
        if (released.has(form) || !('indexedDB' in window)) {
            return;
        }
        if (event.defaultPrevented) {
            // Another script sends this form itself: the badge is forgotten all the same.
            forgetTheBadge();
            return;
        }
        event.preventDefault();
        const submitter = event.submitter instanceof HTMLElement && event.submitter.form === form ? event.submitter : null;
        const waited = new Promise((resolve) => window.setTimeout(() => resolve(null), WAIT));
        Promise.race([forgetTheBadge(), waited]).then((enrollmentId) => {
            if (typeof enrollmentId === 'string') {
                let field = form.querySelector('input[name="' + FIELD + '"]');
                if (field === null) {
                    field = document.createElement('input');
                    field.type = 'hidden';
                    field.name = FIELD;
                    form.append(field);
                }
                field.value = enrollmentId;
            }
            released.add(form);
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter);
            } else {
                form.submit();
            }
        });
    }, true);
})();
