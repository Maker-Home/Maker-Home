// The admin's set-up pages act in place (public/assets/parts.js), driven as an admin does. A mark is set
// on the window before each press, and its surviving the press proves the page was not loaded again:
// blocking an IP address in the modal closes into the list redrawn, and Unblock, confirmed in the
// dialog, takes the row out of it; a key's Edit, saved in the modal, redraws what the key is; and a test
// of a notification the API refuses draws the refusal in the test's card. Each says what was done in the
// shell's notice.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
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

test('a block made in the modal and lifted behind its box each redraw the list in place', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/limits/blocked' });
    const reason = `Guessing passwords ${Date.now()}`;
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/limits/blocked');
    await mark(page);
    await page.getByTestId('openBlockForm').click();
    await modal.getByLabel('IP address or range').fill('203.0.113.16/28');
    await modal.getByLabel('Reason').fill(reason);
    await modal.getByRole('button', { name: 'Block it', exact: true }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: 'The IP address is blocked.' })).toBeVisible();
    await expect(page.getByTestId('blockedAddresses')).toContainText(reason);
    expect(await notLoaded(page)).toBe(true);

    await page.getByTestId('blockedAddresses').getByRole('row').filter({ hasText: reason }).locator('summary').click();
    await modal.getByRole('button', { name: 'Unblock' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The IP address was unblocked.' })).toBeVisible();
    await expect(page.getByTestId('blockedAddresses')).not.toContainText(reason);
    expect(await notLoaded(page)).toBe(true);
});

test('a key changed in the modal closes into what the key is, redrawn in place', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/keys' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await mark(page);
    await page.getByTestId('changeKey').click();
    await modal.getByLabel('Warn if not used for (seconds)').fill('900');
    await modal.getByRole('button', { name: 'Save the key' }).click();
    await expect(modal).toBeHidden();

    await expect(page.getByTestId('notice').filter({ hasText: 'The key was changed.' })).toBeVisible();
    await expect(page.getByTestId('keyEvery')).toHaveText('900 seconds');
    expect(await notLoaded(page)).toBe(true);
});

test('a test of a notification the API refuses draws the refusal in the test\'s card, in place', async ({ page, request }) => {
    await signInAsAdmin(page, request, { fixture: 'integrationScreens', method: 'admin' });
    await openPage(page, '/admin/notifications');
    await page.getByTestId('notification').first().getByRole('link').click();
    await mark(page);

    // The stage has no message transport in use, so the API refuses the test.
    await page.getByRole('button', { name: /^Send a test of the / }).first().click();

    await expect(page.locator('#notificationTest').getByTestId('refusal')).toHaveAttribute('data-code', 'noWorkingChannel');
    expect(await notLoaded(page)).toBe(true);
});
