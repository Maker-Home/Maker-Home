// The member portal's own script (docs/design.md POR-1, POR-2, POR-3; docs/codingStandards.md, JavaScript).
// Every portal page loads it from the frontend's own origin; it is a plain file with no build step.
//
// It does three things:
// - It sends a browser that lacks what the kit's pages need to the page that says to update it. The kit
//   needs light-dark() and relative colours in its stylesheet, so those are what is asked.
// - It registers the portal's service worker, scoped to /portal (public/assets/portal/serviceWorker.js).
// - On the home page it keeps the person's name and last known standing in the browser's local storage,
//   with the moment they were read, for the offline page. It keeps no credential: the token stays on
//   the frontend's server. When storage is refused (a private window), nothing is kept.
// - On the offline page it fills the name, the standing and how long ago it was checked from what it
//   kept, each with textContent. What it kept is forgotten at sign-out by the page shell's own script,
//   on every face (public/assets/signOut.js), under the same key.
//
// It is written for old browsers too, so that one that lacks the kit's needs still runs it to be sent on.

(function () {
    'use strict';

    /** The key what the portal keeps on the phone is stored under; public/assets/signOut.js forgets it. */
    var KEPT = 'mhPortalKept';

    var script = document.currentScript;

    /**
     * Whether the browser has what the kit's stylesheet needs.
     *
     * @returns {boolean}
     */
    function servesTheKit() {
        return typeof window.CSS !== 'undefined'
            && typeof window.CSS.supports === 'function'
            && window.CSS.supports('color', 'light-dark(#000, #fff)')
            && window.CSS.supports('color', 'rgb(from #000 r g b)');
    }

    if (!servesTheKit()) {
        var updateAddress = script !== null ? script.getAttribute('data-update-browser') : null;
        if (updateAddress !== null) {
            window.location.replace(updateAddress);
        }
        return;
    }

    /**
     * What the portal kept on the phone.
     *
     * @returns {?{name: string, standing: string, checkedAt: number}} Null when nothing is kept or storage is refused.
     */
    function kept() {
        try {
            var stored = JSON.parse(window.localStorage.getItem(KEPT) || 'null');
            if (stored !== null && typeof stored.name === 'string' && typeof stored.standing === 'string' && typeof stored.checkedAt === 'number') {
                return stored;
            }
        } catch (refused) {
            // Storage refused or a value that is not ours: as though nothing were kept.
        }
        return null;
    }

    /**
     * Keep the name and standing read now.
     *
     * @param {string} name The person's name.
     * @param {string} standing Their standing in plain words.
     */
    function keep(name, standing) {
        try {
            window.localStorage.setItem(KEPT, JSON.stringify({ name: name, standing: standing, checkedAt: Date.now() }));
        } catch (refused) {
            // Storage refused: the offline page will say nothing is kept.
        }
    }

    /**
     * How long ago a moment was, in words.
     *
     * @param {number} moment Milliseconds since the epoch.
     * @returns {string}
     */
    function ago(moment) {
        var minutes = Math.max(0, Math.floor((Date.now() - moment) / 60000));
        if (minutes < 1) {
            return 'just now';
        }
        if (minutes < 60) {
            return minutes === 1 ? 'a minute ago' : minutes + ' minutes ago';
        }
        var hours = Math.floor(minutes / 60);
        if (hours < 24) {
            return hours === 1 ? 'an hour ago' : hours + ' hours ago';
        }
        var days = Math.floor(hours / 24);
        return days === 1 ? 'a day ago' : days + ' days ago';
    }

    /**
     * Fill the offline page from what was kept.
     *
     * @param {Element} shell The offline card.
     */
    function fillOffline(shell) {
        var stored = kept();
        var field = function (name) {
            return shell.querySelector('[data-field="' + name + '"]');
        };
        if (stored === null) {
            return;
        }
        field('name').textContent = stored.name;
        field('standing').textContent = stored.standing;
        field('checked').textContent = ago(stored.checkedAt);
        field('kept').hidden = false;
        field('nothingKept').hidden = true;
    }

    if ('serviceWorker' in navigator && script !== null) {
        var workerAddress = script.getAttribute('data-service-worker');
        var workerScope = script.getAttribute('data-worker-scope');
        if (workerAddress !== null && workerScope !== null) {
            // A registration that fails leaves the portal working online, as without a worker.
            navigator.serviceWorker.register(workerAddress, { scope: workerScope }).catch(function () {});
        }
    }

    /**
     * Keep the name and standing the page draws now, where it draws them.
     */
    function keepDrawn() {
        var source = document.querySelector('[data-mh-keep]');
        if (source !== null) {
            keep(source.getAttribute('data-name') || '', source.getAttribute('data-standing') || '');
        }
    }

    // The membership's card is a part a press redraws in place (assets/parts.js), so the standing is
    // kept again from the card as it is drawn after a press that redrew it, and after no other: a redraw
    // of another part has not read the standing again.
    document.addEventListener('mh:parts', function (event) {
        var ids = event.detail && Array.isArray(event.detail.ids) ? event.detail.ids : [];
        if (ids.indexOf('homeStanding') !== -1) {
            keepDrawn();
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        keepDrawn();
        var shell = document.querySelector('[data-mh-offline]');
        if (shell !== null) {
            fillOffline(shell);
        }
    });
}());
