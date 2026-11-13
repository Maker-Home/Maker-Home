// The smoke check of a frontend page, shared by the specs that prove the kit meets the project's needs
// (docs/design.md D168, section 5.4): the page passes openPage()'s checks, the browser holds exactly one
// cookie, the frontend's own, and nothing at all reaches the console.

import { openPage } from './pages.js';
import { expect, test } from './watch.js';

/** The one cookie the frontend sets (docs/codingStandards.md, JavaScript). */
export const SESSION_COOKIE = '__Host-mhSession';

/**
 * A test that opens one page of the frontend and makes the smoke checks.
 *
 * @param {string} title The test's sentence.
 * @param {string} address The page's path on the frontend.
 */
export function smokeTest(title, address) {
    test(title, async ({ page, context }) => {
        const logged = [];
        page.on('console', (message) => logged.push(`${message.type()}: ${message.text()}`));

        await openPage(page, address);
        await expect(page.getByRole('main')).toBeVisible();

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
