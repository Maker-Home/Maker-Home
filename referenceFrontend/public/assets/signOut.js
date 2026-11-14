// What a sign-out forgets on this device (docs/design.md POR-3; docs/codingStandards.md, JavaScript):
// the person's name and last known standing that the portal keeps in the browser's local storage for
// its offline page (public/assets/portal/portal.js, under the key below). The page shell loads this file
// on every page, so a form marked data-mh-sign-out forgets them as it is sent from any face: the
// portal's menu, the public pages, the admin screens or a refusal's way out. It loads nothing and talks
// to no address.
'use strict';

(() => {
    /** The key the portal keeps what it shows offline under. */
    const KEPT = 'mhPortalKept';

    document.addEventListener('submit', (event) => {
        if (!(event.target instanceof Element) || !event.target.hasAttribute('data-mh-sign-out')) {
            return;
        }
        try {
            window.localStorage.removeItem(KEPT);
        } catch (refused) {
            // Storage refused: nothing was kept.
        }
    });
})();
