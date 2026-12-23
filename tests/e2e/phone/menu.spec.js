// The public menu on a phone (`docs/reference/architecture.md`): a sheet under the header, opened by its button
// and closed by its own, with script on and off; and with script off the calendar's chips still filter.

import { chipLink, openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

/**
 * Open the public menu's sheet, see the home's entry in it, and close it again.
 *
 * @param {import('@playwright/test').Page} page The page, on a phone.
 */
async function openAndCloseTheSheet(page) {
    const menu = page.getByTestId('publicNavigation');
    await expect(menu).toBeHidden();
    await page.getByRole('link', { name: 'Show the menu' }).click();
    await expect(menu.getByRole('link', { name: 'Home', exact: true })).toBeVisible();
    await page.getByRole('link', { name: 'Hide the menu' }).click();
    await expect(menu).toBeHidden();
}

test('the menu is a sheet under the header that opens and closes', async ({ page }) => {
    await openPage(page, '/');
    await openAndCloseTheSheet(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the menu still opens on a phone and the calendar still filters', async ({ page }) => {
        await page.goto('/');
        await openAndCloseTheSheet(page);

        await page.goto('/');
        await (await chipLink(page.getByTestId('calendar'), 'Free')).click();
        await expect(page).toHaveURL(/\/\?show=free$/);
        await expect(page.getByTestId('calendar').getByRole('link', { name: 'Free', exact: true })).toHaveAttribute('aria-current', 'true');
    });
});
