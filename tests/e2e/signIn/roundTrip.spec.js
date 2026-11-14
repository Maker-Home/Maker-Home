// Signing in through the reference frontend, the whole round trip (docs/design.md API-13, API-14, SEC-19,
// SEC-21): from the frontend's public page the person is sent to the server's sign-in pages, signs in
// there with a password, comes back to the frontend signed in and sees the portal; signing out on the
// frontend signs them out of both, so the portal and the server's own pages each ask them to sign in
// again. Every page passes the checks its app owes: openPage() for the frontend's, checkSignInPage()
// for the server's.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { SESSION_COOKIE } from '../helpers/smoke.js';
import { stage } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';
import { checkSignInPage, serverAddress } from './signInPages.js';

/** A password long enough for any account. */
const PASSWORD = 'a sample password long enough';

/**
 * The full address of a path on the frontend.
 *
 * @param {string} path The path.
 * @returns {string} The address.
 */
function frontendAddress(path) {
    return `${stage.frontendUrl}${path}`;
}

test('a person signs in through the frontend on the server\'s pages, lands back signed in, and signing out signs them out of both', async ({ page, context, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });

    await openPage(page, '/');
    await page.getByTestId('publicNavigation').getByRole('link', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn'));
    await checkSignInPage(page, null);
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(made.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();

    await expect(page).toHaveURL(frontendAddress('/portal'));
    await openPage(page, '/portal');
    await expect(page.getByTestId('greeting')).toHaveText(/^Hello, /);
    await expect(page.getByTestId('portalNavigation').getByRole('button', { name: 'Sign out' })).toBeVisible();
    const frontendHost = new URL(stage.frontendUrl).hostname;
    const frontendCookies = (await context.cookies()).filter((cookie) => cookie.domain === frontendHost);
    expect(frontendCookies.map((cookie) => cookie.name), 'the frontend holds its one cookie').toEqual([SESSION_COOKIE]);

    await page.getByTestId('portalNavigation').getByRole('button', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(frontendAddress('/'));
    await expect(page.getByTestId('publicNavigation').getByRole('link', { name: 'Sign in' })).toBeVisible();

    await page.goto(frontendAddress('/portal'));
    await expect(page).toHaveURL(serverAddress('/signIn'));
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();
    await page.goto(serverAddress('/signIn/security'));
    await expect(page).toHaveURL(serverAddress('/signIn'));
});
