// The admin screens for rate limits, driven as an admin does (docs/design.md SEC-7, SEC-29): the list of
// who is over a limit, blocking an address in the modal over the list and seeing it listed, and lifting
// a block behind its "are you sure".

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, signInAsAdmin } from '../adminSession.js';

test('the rate limits open, and an address is blocked and lifted', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/limits' });
    const reason = `Guessing passwords ${Date.now()}`;

    await openAdminPage(page, '/admin/limits');
    await expect(page.getByTestId('rateLimitHits')).toBeVisible();
    await openAdminPage(page, '/admin/limits/blocked');
    await page.getByTestId('openBlockForm').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal.getByRole('heading', { name: 'Block an IP address' })).toBeVisible();
    await modal.getByLabel('IP address or range').fill('203.0.113.0/28');
    await modal.getByLabel('Reason').fill(reason);
    await modal.getByRole('button', { name: 'Block it', exact: true }).click();
    await expect(modal).toBeHidden();

    await expect(page.getByTestId('notice')).toContainText('The IP address is blocked.');
    await expect(page.getByTestId('blockedAddresses')).toContainText(reason);
    await page.getByTestId('blockedAddresses').getByRole('row').filter({ hasText: reason }).locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Unblock' }).click();
    await expect(page.getByTestId('notice')).toHaveText('The IP address was unblocked.');
    await expect(page.getByTestId('blockedAddresses')).not.toContainText(reason);
});

test('a block made elsewhere is listed and lifted', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/limits/blocked' });
    const block = await runFixture(request, 'securityScreens', 'blockedAddress');

    await openAdminPage(page, '/admin/limits/blocked');
    await page.getByTestId(`lift-${block.publicId}`).locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Unblock' }).click();

    await expect(page.getByTestId('notice')).toHaveText('The IP address was unblocked.');
});
