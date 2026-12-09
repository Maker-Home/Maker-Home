// The member portal's own script (docs/design.md POR-1, POR-2, POR-3; docs/codingStandards.md, JavaScript).
// Every portal page loads it from the frontend's own origin; it is a plain file with no build step.
//
// It does two things:
// - It sends a browser that lacks what the kit's pages need to the page that says to update it. The kit
//   needs light-dark() and relative colours in its stylesheet, so those are what is asked.
// - It registers the portal's service worker, scoped to /portal (public/assets/portal/serviceWorker.js).
//
// It is written for old browsers too, so that one that lacks the kit's needs still runs it to be sent on.

(function () {
    'use strict';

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

    if ('serviceWorker' in navigator && script !== null) {
        var workerAddress = script.getAttribute('data-service-worker');
        var workerScope = script.getAttribute('data-worker-scope');
        if (workerAddress !== null && workerScope !== null) {
            // A registration that fails leaves the portal working online, as without a worker.
            navigator.serviceWorker.register(workerAddress, { scope: workerScope }).catch(function () {});
        }
    }
}());
