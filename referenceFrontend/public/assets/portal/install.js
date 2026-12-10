// The offer to add the portal to the home screen, once (docs/design.md POR-23, POR-2;
// docs/codingStandards.md, JavaScript). A plain file with no build step, loaded from the frontend's own
// origin by every page of the portal but the offline page, each of which draws the offer's bar hidden
// (data-mh-install, in the portal's layout).
//
// It does nothing on a wide screen (62rem and over, where the badge button is hidden too), in the
// installed portal, or in a browser that holds its mark. A browser that offers installation fires
// beforeinstallprompt: the event is kept, and the bar shows Install and Not now; Install opens the
// browser's own prompt. Safari on an iPhone or iPad fires none, so there the bar shows the two taps and
// Got it. Any other browser shows no bar. Any answer, or the portal installed by any means, keeps the mark
// in the browser's local storage and hides the bar. A sign-out does not forget the mark
// (public/assets/signOut.js). When storage is refused (a private window), the bar is shown and no mark is
// kept. The badge screen's own line (public/assets/portal/badge.js) stands apart from this bar.
'use strict';

(() => {
    /** The key the browser's mark is kept under, and its value. */
    const MARK = 'mhPortalInstallOffered';
    const MARKED = '1';

    /** The width from which the bar is never shown, the badge button's. */
    const WIDE = '(min-width: 62rem)';

    /** An iPhone, an iPod, or an iPad that names itself so. */
    const APPLE_PHONE = /iPhone|iPad|iPod/;

    /** Another browser on iOS, which cannot add a site to the home screen. */
    const OTHER_IOS_BROWSER = /CriOS|FxiOS|EdgiOS|OPiOS/;

    const bar = document.querySelector('[data-mh-install]');
    if (bar === null || window.matchMedia(WIDE).matches) {
        return;
    }

    /**
     * Whether the page runs as the installed portal.
     *
     * @returns {boolean}
     */
    const installed = () => window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

    /**
     * Whether this browser holds the mark.
     *
     * @returns {boolean} False when storage is refused.
     */
    const marked = () => {
        try {
            return window.localStorage.getItem(MARK) === MARKED;
        } catch (refused) {
            return false;
        }
    };

    if (installed() || marked()) {
        return;
    }

    /**
     * Keep the mark and hide the bar.
     */
    const answered = () => {
        try {
            window.localStorage.setItem(MARK, MARKED);
        } catch (refused) {
            // Storage refused: no mark is kept.
        }
        bar.hidden = true;
    };

    /**
     * Show the bar with its parts named.
     *
     * @param {string[]} parts The data attributes of the parts to show.
     */
    const show = (parts) => {
        parts.forEach((part) => {
            const element = bar.querySelector('[' + part + ']');
            if (element !== null) {
                element.hidden = false;
            }
        });
        bar.hidden = false;
    };

    /**
     * Whether the browser is Safari on an iPhone or iPad, which offers no prompt of its own.
     *
     * @returns {boolean}
     */
    const appleSafari = () => {
        const agent = navigator.userAgent;
        const apple = APPLE_PHONE.test(agent) || (/Macintosh/.test(agent) && navigator.maxTouchPoints > 1);

        return apple && !OTHER_IOS_BROWSER.test(agent);
    };

    /** The browser's install prompt, kept until Install is pressed. */
    let offered = null;

    // Attached at once, so the event is not missed.
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        offered = event;
        show(['data-mh-install-go', 'data-mh-install-later']);
    });

    window.addEventListener('appinstalled', answered);

    bar.querySelector('[data-mh-install-go]')?.addEventListener('click', async () => {
        const prompt = offered;
        offered = null;
        if (prompt !== null) {
            try {
                await prompt.prompt();
                await prompt.userChoice;
            } catch (refused) {
                // A prompt the browser would not show again: answered all the same.
            }
        }
        answered();
    });
    bar.querySelector('[data-mh-install-later]')?.addEventListener('click', answered);
    bar.querySelector('[data-mh-install-ok]')?.addEventListener('click', answered);

    if (appleSafari()) {
        show(['data-mh-install-steps', 'data-mh-install-ok']);
    }
})();
