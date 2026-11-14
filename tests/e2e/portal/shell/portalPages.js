// What the portal's specs share (docs/design.md section 12): signing a person in at the frontend through
// the server's sign-in pages with the portalGroundScreens fixture's password, opening a portal page with
// the checks every page owes, and giving a fresh proof with the password on the server's proof page.

import { PASSWORD, signIn } from '../../admin/roles/adminScreens.js';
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
 * Give the fresh proof an action asked for with the person's password, on the server's proof page, then
 * press Finish back on the frontend.
 *
 * @param {import('@playwright/test').Page} page The page, on the frontend's page that leads to the proof.
 */
export async function giveFreshProofWithPassword(page) {
    await expect(page.getByTestId('giveProof')).toBeVisible();
    await page.getByRole('link', { name: 'Prove it is you' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.serverUrl}/`));
    await page.getByLabel('Your password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Confirm' }).first().click();
    await expect(page.getByTestId('finishAction')).toBeVisible();
    await page.getByRole('button', { name: 'Finish' }).click();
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
