// The admin screens for rate limits, driven as an admin does (docs/design.md SEC-7, SEC-29): the list of
// who is over a limit, blocking an address and seeing it listed, and lifting a block.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, signInAsAdmin } from '../adminSession.js';

test('the rate limits open, and an address is blocked and lifted', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/limits' });
    const reason = `Guessing passwords ${Date.now()}`;

    await openAdminPage(page, '/admin/limits');
    await expect(page.getByTestId('rateLimitHits')).toBeVisible();
    await openAdminPage(page, '/admin/limits/blocked');
    await page.getByLabel('Address or range').fill('203.0.113.0/28');
    await page.getByLabel('Why').fill(reason);
    await page.getByRole('button', { name: 'Block', exact: true }).click();

    await expect(page.getByTestId('done')).toContainText('The address is blocked.');
    await expect(page.getByTestId('blockedAddresses')).toContainText(reason);
    await page.getByRole('button', { name: 'Lift the block of 203.0.113.0/28' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Lift the block' }).click();
    await expect(page.getByTestId('done')).toHaveText('The block was lifted.');
    await expect(page.getByTestId('blockedAddresses')).not.toContainText(reason);
});

test('a block made elsewhere is listed and lifted', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/limits/blocked' });
    const block = await runFixture(request, 'securityScreens', 'blockedAddress');

    await openAdminPage(page, '/admin/limits/blocked');
    await page.getByTestId(`lift-${block.publicId}`).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Lift the block' }).click();

    await expect(page.getByTestId('done')).toHaveText('The block was lifted.');
});
