// The portal's profile, on a phone (docs/design.md POR-9, D186, W-87, D317): a page that is its form,
// under the record head with Back, Save and Discard; a member keeps their own contact details. Save redraws
// the form in place: a mark set on the window before it survives, so the page was not loaded again.

import { expect, test } from '../../helpers/watch.js';
import { openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('a member changes their own phone number on the page and Save redraws it in place', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');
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

test('a refused change is drawn again on the page with the server\'s words', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');

    await openPortalPage(page, '/portal/profile');
    const tooLong = '5'.repeat(41);
    await page.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(tooLong);
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByTestId('detailsForm').getByTestId('refusal')).toBeVisible();
    await expect(page.getByTestId('detailsForm').getByLabel('Phone', { exact: true })).toHaveValue(tooLong);
    await expect(page).toHaveURL(/\/portal\/profile$/);
});
