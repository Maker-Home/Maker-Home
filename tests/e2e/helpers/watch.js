// The console watch every spec runs under (docs/codingStandards.md, Browser tests): a spec imports `test`
// and `expect` from here and not from @playwright/test.
//
// While a test runs, its browser context is watched, so every page in it is, a page the spec opens itself
// and a popup as much as the page fixture, and so are the requests of its service workers: an uncaught
// page error, a console error, a breach of the content security policy and a request to a host that is
// not the stage's. Any of them fails the test when it ends, with every one listed. A breach is caught
// twice over: the browser logs it as a console error, and a listener for the securitypolicyviolation
// event, added before any of a page's own script runs, logs what it blocked.
//
// A spec that needs a second context, an admin beside a member, makes it with the newContext fixture,
// which applies the same watch and the project's own options, and closes it when the test ends.
//
// A page that refuses answers with its true status, and the browser logs that as a console error of its
// own. A spec about such a page says so first, with expectErrorStatus(page, address, status): the watch
// then lets that one message through, for that one address and that one status, and nothing else.

import { test as base, expect } from '@playwright/test';
import { stage, stageHosts } from './stage.js';

/** The schemes of a request that leaves the browser; data: and blob: never do. */
const NETWORK_SCHEMES = new Set(['http:', 'https:', 'ws:', 'wss:']);

/**
 * The error statuses each watched context's specs said a page would answer with.
 *
 * @type {WeakMap<import('@playwright/test').BrowserContext, { url: string, status: number }[]>}
 */
const expectedStatuses = new WeakMap();

/**
 * The watched contexts made with script off, which axe cannot run in (helpers/accessibility.js).
 *
 * @type {WeakSet<import('@playwright/test').BrowserContext>}
 */
const scriptOff = new WeakSet();

/**
 * Whether a watched context was made with script off.
 *
 * @param {import('@playwright/test').BrowserContext} context The context.
 * @returns {boolean} Whether it was.
 */
export function isScriptOff(context) {
    return scriptOff.has(context);
}

/**
 * Whether a console message is the browser's own report that an address answered with a status a spec
 * said it would.
 *
 * @param {import('@playwright/test').ConsoleMessage} message The message.
 * @param {{ url: string, status: number }[]} expected What the specs said.
 * @returns {boolean} Whether it is.
 */
function isExpectedStatus(message, expected) {
    const url = message.location().url;
    return expected.some((one) => one.url === url
        && message.text().startsWith(`Failed to load resource: the server responded with a status of ${one.status} (`));
}

/**
 * Say that the page about to be opened at an address answers with an error status, so the browser's own
 * console message for it is not a problem. Any other status, any other address and every other message
 * are still caught.
 *
 * @param {import('@playwright/test').Page} page A page of a watched context.
 * @param {string} address The address, on the frontend when it is a path.
 * @param {number} status The status it answers with.
 */
export function expectErrorStatus(page, address, status) {
    const expected = expectedStatuses.get(page.context());
    if (expected === undefined) {
        throw new Error('expectErrorStatus() is for a page of a context the watch is on.');
    }
    expected.push({ url: new URL(address, stage.frontendUrl).href, status });
}

/**
 * Watch a browser context: every page it has or opens, and its service workers' requests.
 *
 * @param {import('@playwright/test').BrowserContext} context The context.
 * @param {string[]} problems Where each problem found is added.
 */
export async function watchContext(context, problems) {
    const hosts = stageHosts();
    const expected = [];
    expectedStatuses.set(context, expected);
    context.on('weberror', (webError) => problems.push(`Page error: ${webError.error().message}`));
    context.on('console', (message) => {
        if (message.type() === 'error' && !isExpectedStatus(message, expected)) {
            problems.push(`Console error: ${message.text()}`);
        }
    });
    context.on('request', (request) => {
        const address = new URL(request.url());
        if (NETWORK_SCHEMES.has(address.protocol) && !hosts.has(address.host)) {
            problems.push(`A request to a host that is not the stage's: ${address.origin}`);
        }
    });
    await context.addInitScript(() => {
        document.addEventListener('securitypolicyviolation', (event) => {
            console.error(`Content security policy breach: ${event.effectiveDirective} blocked ${event.blockedURI || 'an inline script or style'}`);
        });
    });
}

/**
 * Fail the test when anything was found.
 *
 * @param {string[]} problems What was found.
 */
function expectNoProblems(problems) {
    expect(problems, 'A page logged an error, broke its content security policy or reached another host').toEqual([]);
}

export const test = base.extend({
    context: async ({ context, javaScriptEnabled }, use) => {
        const problems = [];
        await watchContext(context, problems);
        if (javaScriptEnabled === false) {
            scriptOff.add(context);
        }

        await use(context);

        expectNoProblems(problems);
    },

    newContext: async ({ browser, contextOptions, baseURL, viewport, userAgent, deviceScaleFactor, isMobile, hasTouch, locale }, use) => {
        const problems = [];
        const made = [];
        await use(async (options = {}) => {
            const context = await browser.newContext({
                ...contextOptions,
                baseURL,
                viewport,
                userAgent,
                deviceScaleFactor,
                isMobile,
                hasTouch,
                locale,
                ...options,
            });
            await watchContext(context, problems);
            if (options.javaScriptEnabled === false) {
                scriptOff.add(context);
            }
            made.push(context);
            return context;
        });
        for (const context of made) {
            await context.close();
        }
        expectNoProblems(problems);
    },
});

export { expect };
