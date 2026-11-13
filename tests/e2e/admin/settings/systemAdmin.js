// What the specs of the system's admin screens share (settings, jobs, audit trail, log and backups): a
// system admin made through the server's fixture, signed in to the frontend as a person is, through the
// server's sign-in page, and the fresh proof given on the server's proof page when the API asks for one
// (docs/design.md API-14, SEC-59). Every page the specs open goes through openPage().

import { runFixture } from '../../helpers/fixtures.js';
import { stage } from '../../helpers/stage.js';
import { expect } from '../../helpers/watch.js';

/** The admin's password, long enough for any account. */
export const PASSWORD = 'a sample password long enough';

/**
 * Make a system admin and sign them in to the frontend, starting from an admin page: the frontend sends
 * the browser to the server's sign-in page and, once signed in, back to that page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @param {string} path The admin page to start from, on the frontend.
 * @returns {Promise<{person: {type: string, publicId: string}, address: string}>} The admin made.
 */
export async function signInAsSystemAdmin(page, request, path) {
    const admin = await runFixture(request, 'systemScreens', 'admin', { password: PASSWORD });
    await page.goto(path);
    await expect(page).toHaveURL(new RegExp(`^${stage.serverUrl}/signIn`));
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(admin.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(`${stage.frontendUrl}${path}`);
    return admin;
}

/**
 * Give the fresh proof an action asks for: follow the frontend's link to the server's proof page, prove
 * it with the admin's password, and press Finish back on the frontend, which sends the action again.
 *
 * @param {import('@playwright/test').Page} page The page, sent to the frontend's page that leads to the proof.
 */
export async function giveFreshProof(page) {
    await page.getByRole('link', { name: 'Prove it is you' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.serverUrl}/signIn/freshProof/`));
    await expect(page.getByTestId('proof-action')).toBeVisible();
    await page.getByLabel('Your password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Confirm' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/`));
    await page.getByRole('button', { name: 'Finish' }).click();
}
