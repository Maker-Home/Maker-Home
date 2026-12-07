// The forged request (docs/design.md SEC-18, D176; docs/codingStandards.md, JavaScript and Browser tests):
// a page on a sibling host name, which is the same site as the frontend and not the same origin, posts a
// form to the frontend in a browser that is signed in there. The browser sends the frontend's cookies with
// it, since the two names are one site and the session's cookie is SameSite=Lax, and marks it as coming
// from the same site. The frontend's forgery check refuses it, because coming from the same site is never
// enough and the form carries no secret of the browser's session, and nothing changes: the browser is
// still signed in. Laravel leaves its check out under PHPUnit, so this is where the refusal is proven.
//
// The sibling page is drawn by the spec itself, held for the whole test, so no request for it leaves the
// browser; its host is the stage's third name (helpers/stage.js).

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { SESSION_COOKIE } from '../helpers/smoke.js';
import { siblingAddress } from '../helpers/stage.js';
import { expect, expectErrorStatus, test } from '../helpers/watch.js';
import { openAccountMenu } from '../portal/shell/portalPages.js';
import { frontendAddress, PASSWORD, signInWithPassword } from './frontendSignInPages.js';

/** The page on the sibling host. */
const FORGED_PAGE = siblingAddress('/forged/signOut');

/**
 * The headers the browser sent with each request, as the browser itself reports them. A routed page's
 * requests carry only the headers the page set in Playwright's own view, without the cookies and the
 * Sec-Fetch headers the browser adds, so they are read from the browser's network events.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<(method: string, url: string) => Promise<Record<string, string>>>} The headers of the
 *     request sent with that method to that address, waited for.
 */
async function sentHeaders(page) {
    const session = await page.context().newCDPSession(page);
    const requests = new Map();
    const headers = new Map();
    session.on('Network.requestWillBeSent', (event) => requests.set(event.requestId, `${event.request.method} ${event.request.url}`));
    session.on('Network.requestWillBeSentExtraInfo', (event) => headers.set(event.requestId, Object.fromEntries(Object.entries(event.headers).map(([name, value]) => [name.toLowerCase(), value]))));
    await session.send('Network.enable');
    return async (method, url) => {
        let found = null;
        await expect.poll(() => {
            const id = [...requests].find(([, sentAs]) => sentAs === `${method} ${url}`)?.[0];
            found = id === undefined ? null : headers.get(id) ?? null;
            return found !== null;
        }, { message: `the browser reported the headers of ${method} ${url}` }).toBe(true);
        return found;
    };
}

test('a form posted to the frontend from a sibling host name is refused and changes nothing', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    await signInWithPassword(page, made.address, PASSWORD, '/portal/security');
    await expect(page).toHaveURL(frontendAddress('/portal/security'));
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');

    await page.route(FORGED_PAGE, (route) => route.fulfill({
        status: 200,
        contentType: 'text/html; charset=utf-8',
        body: `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Another site</title></head><body>`
            + `<form method="post" action="${frontendAddress('/signOut')}"><button type="submit">Send</button></form>`
            + '</body></html>',
    }));
    const sent = await sentHeaders(page);
    await page.goto(FORGED_PAGE);
    expectErrorStatus(page, '/signOut', 419);
    const forged = page.waitForResponse((answer) => answer.url() === frontendAddress('/signOut') && answer.request().method() === 'POST');
    await page.getByRole('button', { name: 'Send' }).click();

    const answer = await forged;
    expect(answer.status(), 'the forgery check refuses the post').toBe(419);
    const headers = await sent('POST', frontendAddress('/signOut'));
    expect(headers['sec-fetch-site'], 'the browser marked it as the same site and not the same origin').toBe('same-site');
    expect(headers.cookie, 'the browser sent the frontend\'s cookies with it').toContain(`${SESSION_COOKIE}=`);
    await expect(page.getByRole('heading', { name: 'Page expired' })).toBeVisible();

    await openPage(page, '/portal/security');
    await expect(page).toHaveURL(frontendAddress('/portal/security'));
    await expect((await openAccountMenu(page)).getByRole('button', { name: 'Sign out' })).toBeVisible();
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
});
