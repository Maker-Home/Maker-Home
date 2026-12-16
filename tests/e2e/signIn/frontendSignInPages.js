// What the specs of signing in on the frontend share (docs/design.md API-13, API-16, SEC-2, SEC-18, D199):
// the frontend's own sign-in form filled in as a person does, signing out from the portal, a watch for
// any visit of the browser to the server's host, which a person signing in on the frontend never makes,
// and a virtual authenticator for a passkey. The frontend's pages are opened with openPage() and the
// server's with the sign-in pages' own helpers (signInPages.js).

import { PASSWORD } from '../admin/adminSession.js';
import { stage } from '../helpers/stage.js';
import { openAccountMenu } from '../portal/shell/portalPages.js';
import { expect, expectErrorStatus } from '../helpers/watch.js';

export { PASSWORD };

/**
 * The full address of a path on the frontend.
 *
 * @param {string} path The path, with any query.
 * @returns {string} The address.
 */
export function frontendUrl(path) {
    return `${stage.frontendUrl}${path}`;
}

/**
 * An address as a pattern for the start of a URL.
 *
 * @param {string} address The address.
 * @returns {RegExp} The pattern.
 */
export function startsWith(address) {
    return new RegExp(`^${address.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`);
}

/**
 * Type an address and a password into the frontend's sign-in form, on the page in hand, and press Sign in.
 *
 * @param {import('@playwright/test').Page} page The page, on the frontend's sign-in form.
 * @param {string} address The address typed.
 * @param {string} password The password typed.
 */
export async function givePassword(page, address, password) {
    const form = page.locator('form[action$="/sign-in/password"]');
    await form.getByLabel('Email address').fill(address);
    await form.getByLabel('Password').fill(password);
    await form.getByRole('button', { name: 'Sign in' }).click();
}

/**
 * Open a page of the frontend that needs a sign-in, be sent to the frontend's sign-in form, and give the
 * password there.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} address The address typed.
 * @param {string} password The password typed.
 * @param {string} [path] The page asked for.
 */
export async function signInWithPassword(page, address, password, path = '/portal') {
    await page.goto(path);
    await expect(page).toHaveURL(startsWith(frontendUrl('/sign-in')));
    await givePassword(page, address, password);
}

/**
 * Sign out from the account menu under the person's name, which lands on the frontend's public home page.
 *
 * @param {import('@playwright/test').Page} page The page, on a portal page.
 */
export async function signOutOfThePortal(page) {
    await (await openAccountMenu(page)).getByRole('button', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(frontendUrl('/'));
    await expect(page.getByTestId('signInLink')).toBeVisible();
}

/**
 * Note every request the browser sends to the server's host from now on.
 *
 * @param {import('@playwright/test').BrowserContext} context The browser's context.
 * @returns {string[]} The addresses, filled in as they are sent.
 */
export function serverVisits(context) {
    const serverHost = new URL(stage.serverUrl).host;
    const visits = [];
    context.on('request', (request) => {
        if (new URL(request.url()).host === serverHost) {
            visits.push(request.url());
        }
    });
    return visits;
}

/**
 * Give the browser a virtual authenticator that answers as a passkey would, with the person present and
 * verified. It holds discoverable credentials, so what it registers is a passkey that signs in alone, and
 * a sign-in page's request as it loads (conditional mediation) is answered at once (docs/design.md
 * SEC-70). With `discoverable` false it is a plain security key, whose credential is a second factor alone.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').BrowserContext} context Its context.
 * @param {{ discoverable?: boolean }} [holds] Whether it holds discoverable credentials.
 */
export async function addVirtualAuthenticator(page, context, { discoverable = true } = {}) {
    const devtools = await context.newCDPSession(page);
    await devtools.send('WebAuthn.enable');
    await devtools.send('WebAuthn.addVirtualAuthenticator', {
        options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: discoverable, hasUserVerification: true, isUserVerified: true },
    });
}

/**
 * Say that the form in a region may be answered in place with a refusal's status, which the browser logs
 * as an error of its own (helpers/watch.js): the address is the one the form posts to, as the page drew it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').Locator} region The form, or the region that holds it.
 * @param {number} status The refusal's status.
 */
export async function mayBeRefusedInPlace(page, region, status) {
    const action = await region.locator('xpath=descendant-or-self::form').first().getAttribute('action');
    expect(action, 'the form says where it posts').toBeTruthy();
    expectErrorStatus(page, action, status);
}

/**
 * The button Done, which a page of the security settings draws as a link or as a button.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {import('@playwright/test').Locator} It.
 */
export function doneButton(page) {
    return page.getByRole('link', { name: 'Done' }).or(page.getByRole('button', { name: 'Done' }));
}

/**
 * Where a page of the security settings asks the browser for a new passkey once its options are drawn,
 * press the button that runs the browser's passkey call and sends its answer (public/assets/passkey.js).
 * A page that runs it without a press has nothing to press.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
export async function runThePasskeyCall(page) {
    const ceremony = page.locator('form[data-mh-passkey]');
    await expect(ceremony.or(page.getByTestId('recoveryCodes'))).toBeVisible();
    if ((await ceremony.count()) > 0) {
        await ceremony.getByRole('button').first().click();
    }
}
