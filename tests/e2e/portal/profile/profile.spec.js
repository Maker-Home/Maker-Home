// The portal's profile on a phone, a page that is its form under the record head, whose Save redraws the
// form in place (POR-9, W-87).

import { expect, test } from '../../helpers/watch.js';
import { openPortalPage } from '../shell/portalPages.js';

test('a member changes their own phone number on the page and Save redraws it in place', async ({ page }) => {
    const phone = `+1555${String(Date.now()).slice(-7)}`;

    await openPortalPage(page, '/portal/profile');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(phone);
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByTestId('notice').filter({ hasText: 'Profile saved' })).toBeVisible();
    await expect(page.getByTestId('detailsForm').getByLabel('Phone', { exact: true })).toHaveValue(phone);
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});
