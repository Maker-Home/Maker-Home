// The portal's service worker, of the project's own (docs/design.md POR-3, ACC-28; docs/codingStandards.md,
// JavaScript). /portal/service-worker.js answers this file, and the portal's script registers it with the
// scope /portal.
//
// What it keeps: one generic page, the badge page, and the files it loads, and nothing else. It fetches
// them itself, at install, with no cookie, so nothing it keeps was ever an answer to a signed-in request,
// and the page holds no personal data: the badge's script fills it in on the phone. It never puts an
// answer it passes through into its store.
//
// What it answers:
// - The badge page: from its store first, so a tap never waits on a weak signal; from the network where
//   the store does not hold it.
// - Any other page of the portal opened with no network: the badge page, so the installed portal opens
//   as the badge. With the network, the page as the frontend answers it, untouched.
// - A file under /assets/ or /organization/logos/ (the organization's logo and the icons made from it,
//   which the page's header and head name) that it keeps: from its store. Any other file: from the
//   network, untouched.
// - Anything else, another method or another origin among it: not touched at all.
//
// The version in the worker's own address is the shell's (App\Support\Portal\PortalShell): a changed
// shell is a new worker, which keeps that version's files under a store of its own and drops the last.

'use strict';

/** The badge page, the one page it keeps. */
var BADGE = '/portal/badge';

/** The store this version of the worker keeps its files in. */
var PREFIX = 'mhPortalShell-';
var STORE = PREFIX + (new URL(self.location.href).searchParams.get('v') || '0');

/**
 * The files under /assets/ and /organization/logos/ that a page loads, read from its markup, by their
 * paths, whether the page names them by the path alone or with this origin in front.
 *
 * @param {string} html The page.
 * @returns {string[]} Their addresses, each once.
 */
function assetsOf(html) {
    var found = [];
    // An address may be written whole, with this origin in front of its path: the path alone is kept.
    var pattern = /(?:src|href)="(?:https?:\/\/[^\/"]+)?(\/(?:assets|organization\/logos)\/[^"]+)"/g;
    var match = pattern.exec(html);
    while (match !== null) {
        if (found.indexOf(match[1]) === -1) {
            found.push(match[1]);
        }
        match = pattern.exec(html);
    }
    return found;
}

/**
 * Fetch a file to keep, with no cookie and past the browser's own store.
 *
 * @param {string} address The file's address on this origin.
 * @returns {Promise<Response>}
 */
function fetchToKeep(address) {
    return fetch(address, { credentials: 'omit', cache: 'no-store', redirect: 'error' }).then(function (answer) {
        if (!answer.ok) {
            throw new Error(address + ' answered ' + answer.status + ', so the offline shell is not kept.');
        }
        return answer;
    });
}

/**
 * Keep one page, once the files it loads are kept.
 *
 * @param {Cache} store The store.
 * @param {string} address The page's address.
 * @returns {Promise<void>}
 */
function keepPage(store, address) {
    return fetchToKeep(address).then(function (page) {
        return page.clone().text().then(function (html) {
            return Promise.all(assetsOf(html).map(function (asset) {
                return fetchToKeep(asset).then(function (file) {
                    return store.put(asset, file);
                });
            })).then(function () {
                return store.put(address, page);
            });
        });
    });
}

/**
 * Keep the badge page and the files it loads.
 *
 * @returns {Promise<void>}
 */
function keepTheShell() {
    return caches.open(STORE).then(function (store) {
        return keepPage(store, BADGE);
    });
}

self.addEventListener('install', function (event) {
    event.waitUntil(keepTheShell().then(function () {
        return self.skipWaiting();
    }));
});

self.addEventListener('activate', function (event) {
    event.waitUntil(caches.keys().then(function (names) {
        return Promise.all(names.filter(function (name) {
            return name.indexOf(PREFIX) === 0 && name !== STORE;
        }).map(function (name) {
            return caches.delete(name);
        }));
    }).then(function () {
        return self.clients.claim();
    }));
});

self.addEventListener('fetch', function (event) {
    var request = event.request;
    if (request.method !== 'GET') {
        return;
    }
    var address = new URL(request.url);
    if (address.origin !== self.location.origin) {
        return;
    }
    if (request.mode === 'navigate' && address.pathname === BADGE) {
        event.respondWith(caches.open(STORE).then(function (store) {
            return store.match(BADGE);
        }).then(function (page) {
            return page || fetch(request);
        }));
        return;
    }
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(function () {
            return caches.open(STORE).then(function (store) {
                return store.match(BADGE);
            }).then(function (page) {
                return page || Response.error();
            });
        }));
        return;
    }
    if (address.pathname.indexOf('/assets/') === 0 || address.pathname.indexOf('/organization/logos/') === 0) {
        event.respondWith(caches.open(STORE).then(function (store) {
            return store.match(address.pathname + address.search);
        }).then(function (kept) {
            return kept || fetch(request);
        }));
    }
});
