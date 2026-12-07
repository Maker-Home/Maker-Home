// The admin's set-up pages act in place (public/assets/parts.js), driven as an admin does: a key's page,
// saved by its head's Save, redraws its form, and a mark set on the window before the press survives it,
// so the page was not loaded again.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, signInAsAdmin } from '../adminSession.js';

/**
 * Set the mark that a load of the page would clear.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function mark(page) {
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
}

/**
 * Whether the page was loaded again since the mark was set.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<boolean>}
 */
async function notLoaded(page) {
    return page.evaluate(() => window.mhNotLoaded === true);
}

test('a key saved on its page redraws its form in place', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/keys' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await mark(page);
    await page.getByLabel('Warn if not used for (seconds)').fill('900');
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByTestId('notice').filter({ hasText: 'Key saved' })).toBeVisible();
    await expect(page.getByLabel('Warn if not used for (seconds)')).toHaveValue('900');
    expect(await notLoaded(page)).toBe(true);
});
