// What the portal's specs share (docs/design.md section 12): signing a person in on the frontend's own
// sign-in form with the portalGroundScreens fixture's password, opening a portal page with the checks
// every page owes, and giving a fresh proof with the password in the dialog the frontend draws over the
// page.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect } from '../../helpers/watch.js';

export { PASSWORD };

/** The key the portal's script keeps the person's name and standing under (public/assets/portal/portal.js). */
export const KEPT = 'mhPortalKept';

/**
 * A member in good standing, signed in at the portal.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @param {string} [path] The portal page to start from.
 * @returns {Promise<{ person: object, address: string, membership: object }>} The member.
 */
export async function signInAsPortalMember(page, request, path = '/portal') {
    const member = await runFixture(request, 'portalGroundScreens', 'member', { password: PASSWORD });
    await signIn(page, member, path);
    return member;
}

/**
 * Open a portal page and make the checks every page owes.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} path The page's path.
 */
export async function openPortalPage(page, path) {
    await openPage(page, path);
    await expect(page.getByTestId('portalNavigation')).toBeVisible();
}

/**
 * Give the fresh proof an action asked for with the person's password, in the dialog the frontend drew
 * over the page the action was pressed on, whose one press of Confirm sends the kept form.
 *
 * @param {import('@playwright/test').Page} page The page, with the dialog open.
 */
export async function giveFreshProofWithPassword(page) {
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();
    const form = dialog.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await form.getByRole('button', { name: 'Confirm' }).click();
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/`));
}

/**
 * Wait until the portal's service worker controls the page, reloading once it is active.
 *
 * @param {import('@playwright/test').Page} page The page, on a portal page.
 * @returns {Promise<string>} The worker's scope.
 */
export async function waitForTheWorker(page) {
    const scope = await page.evaluate(async () => (await navigator.serviceWorker.ready).scope);
    if (!(await page.evaluate(() => navigator.serviceWorker.controller !== null))) {
        await page.reload();
    }
    await expect.poll(() => page.evaluate(() => navigator.serviceWorker.controller !== null)).toBe(true);
    return scope;
}
