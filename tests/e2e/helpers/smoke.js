// The smoke check of a frontend page, shared by the specs that prove the kit meets the project's needs
// (docs/design.md D168, section 5.4): the page passes openPage()'s checks, the browser holds exactly one
// cookie, the frontend's own, nothing at all reaches the console, and, where the test names one, the page
// is drawn in that theme. A browser signed in through the
// frontend holds a second cookie of the frontend's, the browser's handle (API-16, D199), set by the first
// call of signing in: a page nobody has signed in on sets only the first, and expectFrontendCookies()
// checks the two for a spec that signed in, with the third a browser that opened the portal holds, the
// device id of the badge's enrollment (docs/design.md ACC-26).

import { openPage } from './pages.js';
import { expect, test } from './watch.js';

/** The cookie that names the frontend's session store entry (docs/codingStandards.md, JavaScript). */
export const SESSION_COOKIE = '__Host-mhSession';

/** The cookie that holds the browser's handle at the sign-in part, encrypted with the frontend's key. */
export const BROWSER_COOKIE = '__Host-mhBrowser';

/** The cookie that holds the browser's device id, which a portal page sets for the badge's enrollment. */
export const DEVICE_COOKIE = '__Host-mhDevice';

/**
 * Assert that the browser holds exactly the frontend's cookies of a browser signed in through it that has
 * opened the portal: the two of signing in and the device id, each for the exact host, unreadable by
 * scripts and sent only securely, the handle's sent on a link followed from elsewhere; and none at all
 * from the server.
 *
 * @param {import('@playwright/test').BrowserContext} context The browser's context.
 * @param {{ frontendUrl: string, serverUrl: string }} addresses The stage's two addresses.
 */
export async function expectFrontendCookies(context, { frontendUrl, serverUrl }) {
    const cookies = await context.cookies();
    const frontendHost = new URL(frontendUrl).hostname;
    const ofFrontend = cookies.filter((cookie) => cookie.domain === frontendHost).sort((a, b) => a.name.localeCompare(b.name));
    expect(ofFrontend.map((cookie) => cookie.name), 'the frontend holds its two cookies of signing in and the device id, and no other').toEqual([BROWSER_COOKIE, DEVICE_COOKIE, SESSION_COOKIE]);
    for (const cookie of ofFrontend) {
        expect(cookie, `${cookie.name} is for the exact host, unreadable by scripts and sent only securely`).toMatchObject({ path: '/', httpOnly: true, secure: true });
    }
    expect(ofFrontend[0].sameSite, 'the handle\'s cookie is sent on a link followed from elsewhere').toBe('Lax');
    const serverHost = new URL(serverUrl).hostname;
    expect(cookies.filter((cookie) => cookie.domain === serverHost).map((cookie) => cookie.name), 'the server set no cookie').toEqual([]);
}

/**
 * A test that opens one page of the frontend and makes the smoke checks.
 *
 * @param {string} title The test's sentence.
 * @param {string} address The page's path on the frontend.
 * @param {{ theme?: string }} [expected] The theme the page is drawn in, where the test holds it to one.
 */
export function smokeTest(title, address, { theme } = {}) {
    test(title, async ({ page, context }) => {
        const logged = [];
        page.on('console', (message) => logged.push(`${message.type()}: ${message.text()}`));

        await openPage(page, address);
        await expect(page.getByRole('main')).toBeVisible();
        if (theme !== undefined) {
            await expect(page.locator('html')).toHaveAttribute('data-bs-theme', theme);
        }

        const cookies = await context.cookies();
        expect(cookies.map((cookie) => cookie.name), 'the browser holds exactly the frontend\'s cookie').toEqual([SESSION_COOKIE]);
        expect(cookies[0], 'the cookie is for the exact host, unreadable by scripts and sent only securely').toMatchObject({
            domain: new URL(page.url()).hostname,
            path: '/',
            httpOnly: true,
            secure: true,
        });
        expect(logged, 'nothing reached the console').toEqual([]);
    });
}
