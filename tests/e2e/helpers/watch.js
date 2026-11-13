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

import { test as base, expect } from '@playwright/test';
import { stageHosts } from './stage.js';

/** The schemes of a request that leaves the browser; data: and blob: never do. */
const NETWORK_SCHEMES = new Set(['http:', 'https:', 'ws:', 'wss:']);

/**
 * Watch a browser context: every page it has or opens, and its service workers' requests.
 *
 * @param {import('@playwright/test').BrowserContext} context The context.
 * @param {string[]} problems Where each problem found is added.
 */
export async function watchContext(context, problems) {
    const hosts = stageHosts();
    context.on('weberror', (webError) => problems.push(`Page error: ${webError.error().message}`));
    context.on('console', (message) => {
        if (message.type() === 'error') {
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
    context: async ({ context }, use) => {
        const problems = [];
        await watchContext(context, problems);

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
