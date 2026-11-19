// The filters of the rate limits page, which are links (docs/codingStandards.md, Pages): a chip pressed
// redraws the choices and the list in place, without loading the page, the address follows, and Back
// draws the list as it stood before.

import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, signInAsAdmin } from '../adminSession.js';

/**
 * Mark what the list draws now, so a redraw shows as the mark gone while the page stays the same.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function markTheList(page) {
    await page.evaluate(() => {
        document.querySelector('#hitsList > .card-header').setAttribute('data-drawn-before', '');
    });
}

test('a chip filters the list in place and Back returns the list before', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/limits' });
    await openAdminPage(page, '/admin/limits');
    const chips = page.getByTestId('limitFilters');
    const before = page.locator('#hitsList > [data-drawn-before]');
    await expect(chips.locator('a[aria-current="true"]')).toHaveText('All');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await markTheList(page);

    await chips.getByRole('link', { name: 'Signing in', exact: true }).click();
    await expect(page).toHaveURL(/\/admin\/limits\?rateLimitClass=signIn$/);
    await expect(chips.locator('a[aria-current="true"]')).toHaveText('Signing in');
    await expect(before).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'the chip redrew the list in place').toBe(true);

    await markTheList(page);
    await page.goBack();
    await expect(page).toHaveURL(/\/admin\/limits$/);
    await expect(chips.locator('a[aria-current="true"]')).toHaveText('All');
    await expect(before).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'Back redrew the list in place').toBe(true);
});
