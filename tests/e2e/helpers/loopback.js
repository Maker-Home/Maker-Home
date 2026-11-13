// Names ending in .localhost mean the loopback for Node as they do for the browser (docs/design.md R41).
//
// Chromium sends every such name to the loopback by itself; Node asks the network's DNS, where the
// development stack gives server.localhost and frontend.localhost to its own web server. So without this a
// call a spec makes from Node, through the request fixture, page.request or context.request, would reach
// the development web server and not the stage. Importing this module answers every lookup of a
// .localhost name with the loopback, for Playwright's own requests (dns.promises.lookup) and for anything
// else that resolves through Node (dns.lookup), so one address serves the page and the call alike and a
// call made with the page's context carries its cookies. stage.js imports it first, so the configuration
// and every worker have it before any request is made.

import dns from 'node:dns';
import util from 'node:util';

/**
 * Whether a host name is one of the loopback's: localhost itself or a name ending in .localhost.
 *
 * @param {string} hostname The name.
 * @returns {boolean} Whether it is.
 */
export function isLoopbackName(hostname) {
    const name = hostname.toLowerCase().replace(/\.$/, '');
    return name === 'localhost' || name.endsWith('.localhost');
}

/**
 * The loopback's address as a lookup gives it, in the shape its options ask for.
 *
 * @param {object|number|undefined} options The lookup's options, or its family.
 * @returns {{ address: string, family: number }|Array<{ address: string, family: number }>} The answer.
 */
function loopbackAnswer(options) {
    const answer = { address: '127.0.0.1', family: 4 };
    return typeof options === 'object' && options !== null && options.all ? [answer] : answer;
}

const lookup = dns.lookup;
const lookupPromise = dns.promises.lookup;

/**
 * dns.lookup, with .localhost names sent to the loopback.
 *
 * @param {string} hostname The name.
 * @param {...unknown} rest The options, when given, and the callback.
 * @returns {unknown} What dns.lookup returns.
 */
function lookupLoopback(hostname, ...rest) {
    if (typeof hostname !== 'string' || !isLoopbackName(hostname)) {
        return lookup(hostname, ...rest);
    }
    const callback = rest.pop();
    const answer = loopbackAnswer(rest[0]);
    process.nextTick(() => (Array.isArray(answer) ? callback(null, answer) : callback(null, answer.address, answer.family)));
    return undefined;
}

/**
 * dns.promises.lookup, with .localhost names sent to the loopback.
 *
 * @param {string} hostname The name.
 * @param {object|number} [options] The lookup's options, or its family.
 * @returns {Promise<unknown>} What dns.promises.lookup answers.
 */
async function lookupPromiseLoopback(hostname, options) {
    if (typeof hostname !== 'string' || !isLoopbackName(hostname)) {
        return lookupPromise(hostname, options);
    }
    return loopbackAnswer(options);
}

lookupLoopback[util.promisify.custom] = lookupPromiseLoopback;
dns.lookup = lookupLoopback;
dns.promises.lookup = lookupPromiseLoopback;
