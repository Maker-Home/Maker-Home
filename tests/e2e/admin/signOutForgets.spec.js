// Signing out forgets on the device what the portal keeps for its offline page (docs/design.md POR-3),
// from whichever face the person signs out of, on a desktop: the portal's home keeps the person's name
// and standing in the browser's storage, and a sign-out from the public page or from an admin screen
// leaves nothing kept, as one from the portal's own menu does.

import { openPage } from '../helpers/pages.js';
import { stage } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';
import { signIn, signInAsAdmin } from './adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The key the portal keeps what it shows offline under (public/assets/portal/portal.js). */
const KEPT = 'mhPortalKept';

/**
 * What the portal keeps on the device now.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string | null>} The kept value, or null when nothing is kept.
 */
function kept(page) {
    return page.evaluate((key) => window.localStorage.getItem(key), KEPT);
}

/**
 * Open the portal's home and see it keep the person's name and standing.
 *
 * @param {import('@playwright/test').Page} page The page, signed in.
 */
async function keepOnTheDevice(page) {
    await openPage(page, '/portal');
    await expect.poll(() => kept(page)).not.toBeNull();
}

test('a sign-out from the public page and from an admin screen leaves nothing of the portal kept', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);

    await keepOnTheDevice(page);
    await openPage(page, '/');
    await page.getByTestId('publicNavigation').getByRole('button', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/?$`));
    expect(await kept(page)).toBeNull();

    await signIn(page, admin, '/portal');
    await keepOnTheDevice(page);
    await openPage(page, '/admin');
    await page.getByTestId('adminNavigation').getByRole('button', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/?$`));
    expect(await kept(page)).toBeNull();
});
