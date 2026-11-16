// The portal face's smoke, on a phone with touch: the component page in the portal's layout, and in the
// kit's own shell for the member area (docs/design.md D168). Then what the kit's parts do on a phone: the
// menu is a sheet opened by a link to its id, with the switch first, with script on and off; a table
// stacks its rows as blocks and leaves out a minor cell; the calendar is a list by day with no month.

import { openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

smokeTest('the component page in the portal layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/portal');

smokeTest('the component page in the kit\'s member shell passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/shell/member');

/**
 * Open the menu's sheet, see the switch first in it and the entries under it, and close it again.
 *
 * @param {import('@playwright/test').Page} page The page, on a phone.
 */
async function openAndCloseTheSheet(page) {
    const menu = page.getByTestId('portalNavigation');
    await expect(menu).toBeHidden();
    await expect(page.getByTestId('areaSwitch')).toBeHidden();

    await page.getByRole('link', { name: 'Show the menu' }).click();
    await expect(menu).toBeVisible();
    await expect(menu.getByTestId('areaSwitchInMenu')).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Home' })).toHaveAttribute('aria-current', 'page');
    await expect(menu.getByRole('link', { name: 'Classes and events' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Show the menu' })).toBeHidden();

    await page.getByRole('link', { name: 'Hide the menu' }).click();
    await expect(menu).toBeHidden();
}

test('on a phone the menu opens as a sheet under the header with the switch first', async ({ page }) => {
    await openPage(page, '/components/shell/member');
    await openAndCloseTheSheet(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the menu still opens and closes, and a group still opens', async ({ page }) => {
        await page.goto('/components/shell/member');
        await openAndCloseTheSheet(page);

        await page.getByRole('link', { name: 'Show the menu' }).click();
        const menu = page.getByTestId('portalNavigation');
        await menu.locator('summary', { hasText: 'Membership' }).click();
        await expect(menu.getByRole('link', { name: 'Account' })).toBeVisible();
    });
});

test('a table stacks its rows on a phone, each cell under its heading, a minor cell left out', async ({ page }) => {
    await openPage(page, '/components/shell/member');

    const table = page.getByTestId('stackingTable');
    await expect(table.getByText('Sample Person')).toBeVisible();
    await expect(table.getByText(/Prefers to be reached by email/)).toBeHidden();
    const cell = table.getByText('First plan');
    await expect(cell).toHaveAttribute('data-label', 'Plan');
    expect(await cell.evaluate((element) => getComputedStyle(element).display), 'the cell is a line of its row').toBe('block');
    expect(await cell.evaluate((element) => getComputedStyle(element, '::before').content), 'the line says its heading').toBe('"Plan: "');
});

test('the calendar on a phone is a list by day with no month beside it', async ({ page }) => {
    await openPage(page, '/components/shell/member');

    const calendar = page.getByTestId('sampleCalendar');
    await expect(calendar.getByRole('link', { name: /Introduction to welding/ })).toBeVisible();
    await expect(calendar.getByRole('link', { name: 'Mine', exact: true })).toBeVisible();
    await expect(calendar.getByRole('heading', { name: /^[A-Z][a-z]+ \d{4}$/ }), 'the month, whose heading names its year, is not drawn').toBeHidden();
});
