// The console watch every spec runs under (docs/codingStandards.md, Browser tests): a spec imports `test`
// and `expect` from here and not from @playwright/test.
//
// While a test runs, its page is watched for an uncaught page error, a console error, a breach of the
// content security policy and a request to a host that is not the stage's. Any of them fails the test
// when it ends, with every one listed. A breach is caught twice over: the browser logs it as a console
// error, and a listener for the securitypolicyviolation event, added before any of the page's own
// script runs, logs what it blocked.

import { test as base, expect } from '@playwright/test';
import { stageHosts } from './stage.js';

/** The schemes of a request that leaves the browser; data: and blob: never do. */
const NETWORK_SCHEMES = new Set(['http:', 'https:', 'ws:', 'wss:']);

export const test = base.extend({
    page: async ({ page }, use) => {
        const problems = [];
        const hosts = stageHosts();
        page.on('pageerror', (error) => problems.push(`Page error: ${error.message}`));
        page.on('console', (message) => {
            if (message.type() === 'error') {
                problems.push(`Console error: ${message.text()}`);
            }
        });
        page.on('request', (request) => {
            const address = new URL(request.url());
            if (NETWORK_SCHEMES.has(address.protocol) && !hosts.has(address.host)) {
                problems.push(`A request to a host that is not the stage's: ${address.origin}`);
            }
        });
        await page.addInitScript(() => {
            document.addEventListener('securitypolicyviolation', (event) => {
                console.error(`Content security policy breach: ${event.effectiveDirective} blocked ${event.blockedURI || 'an inline script or style'}`);
            });
        });

        await use(page);

        expect(problems, 'The page logged an error, broke its content security policy or reached another host').toEqual([]);
    },
});

export { expect };
