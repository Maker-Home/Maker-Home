// What every sign-in page the server serves must do (docs/design.md API-13, SEC-18, D190): carry a content
// security policy that allows no stylesheet and no script but the server's own files, set exactly one
// cookie, the pages' own, pass axe in the dark theme they are shown in and work at 360 pixels wide.
// openSignInPage() opens a page of the server's sign-in pages and makes those checks, under the console
// watch of the test that calls it.

import { checkAccessibility } from '../helpers/accessibility.js';
import { checkNoSidewaysScroll, NARROWEST } from '../helpers/pages.js';
import { stage } from '../helpers/stage.js';
import { expect } from '../helpers/watch.js';

/** The one cookie the sign-in pages set. */
export const SIGN_IN_COOKIE = '__Host-mhSignIn';

/**
 * The full address of a path on the server.
 *
 * @param {string} path The path, with any query.
 * @returns {string} The address.
 */
export function serverAddress(path) {
    return `${stage.serverUrl}${path}`;
}

/**
 * Assert that the page in hand is a sign-in page that keeps the rules: its policy, axe and its width, at
 * the project's width and again at 360 pixels wide.
 *
 * @param {import('@playwright/test').Page} page The page, opened.
 * @param {import('@playwright/test').Response | null} response Its answer, when the test has it.
 */
export async function checkSignInPage(page, response) {
    if (response !== null) {
        const policy = response.headers()['content-security-policy'] ?? '';
        expect(policy, `${response.url()} allows no script and no style but the server's own files`).toMatch(/^default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'/);
        expect(response.headers()['cache-control'] ?? '', 'nothing is stored along the way').toContain('no-store');
    }
    await expect(page.locator('html'), 'the page shows the kit\'s light theme').toHaveAttribute('data-bs-theme', 'light');
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
    const size = page.viewportSize();
    if (size !== null && size.width !== NARROWEST) {
        await page.setViewportSize({ width: NARROWEST, height: size.height });
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        await page.setViewportSize(size);
    }
}

/**
 * Open a sign-in page and make the checks.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} path The page's path on the server.
 * @returns {Promise<import('@playwright/test').Response>} The page's answer.
 */
export async function openSignInPage(page, path) {
    const response = await page.goto(serverAddress(path));
    expect(response, `${path} answered`).not.toBeNull();
    expect(response.status(), `${path} answered with a page`).toBe(200);
    await checkSignInPage(page, response);
    return response;
}

/**
 * Assert that the browser holds the pages' one cookie and no other from the server.
 *
 * @param {import('@playwright/test').BrowserContext} context The browser's context.
 */
export async function expectOneCookie(context) {
    const host = new URL(stage.serverUrl).hostname;
    const cookies = (await context.cookies()).filter((cookie) => cookie.domain === host);
    expect(cookies.map((cookie) => cookie.name), 'the server set exactly the sign-in pages\' cookie').toEqual([SIGN_IN_COOKIE]);
    expect(cookies[0]).toMatchObject({ path: '/', httpOnly: true, secure: true });
}
