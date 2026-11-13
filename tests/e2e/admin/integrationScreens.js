// What the specs of the admin screens for providers, hooks, notifications and imports share: a system
// admin made by the integration screens' fixture and signed in to the frontend as a person does it,
// through the server's sign-in pages, and the fresh proof given on the server's page when an operation
// asks for one (docs/design.md SEC-59).

import { runFixture } from '../helpers/fixtures.js';
import { expect } from '../helpers/watch.js';

/** A password long enough for any account. */
export const PASSWORD = 'a sample admin password long enough';

/**
 * Make a system admin and sign the browser in to the frontend as them.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @returns {Promise<{ address: string }>} The admin's sign-in address.
 */
export async function signInAsAdmin(page, request) {
    const made = await runFixture(request, 'integrationScreens', 'admin', { password: PASSWORD });
    await page.goto('/admin');
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(made.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await expect(page.getByTestId('adminNavigation')).toBeVisible();
    return { address: made.address };
}

/**
 * Give the fresh proof the server's page asks for, with the admin's password, and wait to be back on the
 * frontend.
 *
 * @param {import('@playwright/test').Page} page The page, on the server's proof page.
 */
export async function giveFreshProof(page) {
    await page.getByLabel('Your password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Confirm' }).first().click();
    await expect(page.getByTestId('adminNavigation')).toBeVisible();
}
