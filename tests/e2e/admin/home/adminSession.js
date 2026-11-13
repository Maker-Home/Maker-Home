// Signing an admin in through the reference frontend, as a person does, for the admin screens' specs:
// the fixture makes an admin with a password and a role of their own (AdminScreensFixture), the
// frontend's admin home sends the browser to the server's sign-in page, the password is typed there, and
// the browser comes back signed in to the page it asked for.

import { runFixture } from '../../helpers/fixtures.js';
import { expect } from '../../helpers/watch.js';

/** A password long enough for any account. */
export const PASSWORD = 'a sample password long enough';

/**
 * A word no other run or spec has used, for names a spec searches for.
 *
 * @param {string} prefix What the word starts with.
 * @returns {string} The word.
 */
export function ownWord(prefix) {
    return `${prefix}${Date.now().toString(36)}${Math.floor(Math.random() * 1e6).toString(36)}`;
}

/**
 * Make an admin and sign the browser in as them at the frontend.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @returns {Promise<{ person: { type: string, publicId: string }, address: string }>} The admin the fixture made.
 */
export async function signInAsAdmin(page, request) {
    const admin = await runFixture(request, 'adminScreens', 'admin', { password: PASSWORD });
    await page.goto('/admin');
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(admin.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByRole('heading', { name: 'Your queues' })).toBeVisible();
    return admin;
}
