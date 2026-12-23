// What the portal's specs share (`docs/requirements/portal.md`): the member the setup project signed in,
// whose state the portal project's browser holds; signing a fresh member in on the frontend's own sign-in
// form with the portalGroundScreens fixture's password, for a spec that changes the member's sign-in;
// opening a portal page with the checks every page owes; and giving a reauthentication with the password
// in the dialog the frontend draws over the page.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { readSignedIn, stage } from '../../helpers/stage.js';
import { expect } from '../../helpers/watch.js';

export { PASSWORD };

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
 * The member the setup project signed in, whose state the portal project's browser holds: open a page as
 * them and see it opened, not sent to sign in.
 *
 * @param {import('@playwright/test').Page} page The page, of a context with the member's stored state.
 * @param {string} [path] The portal page to open.
 * @returns {Promise<{ person: object, address: string, membership: object }>} The member.
 */
export async function signedInMember(page, path = '/portal') {
    await page.goto(path);
    await expect(page).toHaveURL(`${stage.frontendUrl}${path}`);
    return readSignedIn().member;
}

/**
 * Open a portal page and make the checks every page owes. The member's menu is in the page, though on a
 * phone it is hidden until its button opens it ({@link openPortalMenu}).
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} path The page's path.
 */
export async function openPortalPage(page, path) {
    await openPage(page, path);
    await expect(page.getByTestId('portalNavigation')).toHaveCount(1);
}

/**
 * Open the account menu under the person's name, where their profile, their sign-in and security and
 * signing out are, and answer it. It is a <details> element, so it is opened by a press of its heading.
 *
 * @param {import('@playwright/test').Page} page The page, on a signed-in page.
 * @returns {Promise<import('@playwright/test').Locator>} The open account menu.
 */
export async function openAccountMenu(page) {
    const menu = page.getByTestId('accountMenu');
    if (!(await menu.evaluate((element) => element.open))) {
        await menu.locator(':scope > summary').click();
    }
    await expect(menu.getByTestId('signedIn')).toBeVisible();
    return menu;
}

/**
 * Open the member's menu: on a phone by its button, which shows the menu as a sheet under the header; on
 * a wide screen it is along the top already. Answer the menu.
 *
 * @param {import('@playwright/test').Page} page The page, on a portal page.
 * @returns {Promise<import('@playwright/test').Locator>} The menu, shown.
 */
export async function openPortalMenu(page) {
    const menu = page.getByTestId('portalNavigation');
    const button = page.getByRole('link', { name: 'Show the menu' });
    if (await button.isVisible()) {
        await button.click();
    }
    await expect(menu).toBeVisible();
    return menu;
}

/**
 * Give the reauthentication an action asked for with the person's password, in the dialog the frontend drew
 * over the page the action was pressed on, whose one press of Confirm sends the kept form.
 *
 * @param {import('@playwright/test').Page} page The page, with the dialog open.
 */
export async function answerReauthenticationWithPassword(page) {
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
