// The tablet's smoke until check-in and hand-over have screens of their own: the component page in the
// admin layout, and in the kit's own shell in each area, at a tablet's size and with touch (docs/design.md
// D168). On a tablet the menu is still a sheet opened by a link to its id, and a list's filters with one
// on are drawn open.

import { openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

smokeTest('the component page in the admin layout works on a tablet', '/components/admin');

for (const area of ['public', 'member', 'admin']) {
    smokeTest(`the component page in the kit's ${area} shell works on a tablet`, `/components/shell/${area}`);
}

test('on a tablet the admin menu is a sheet, and the filters with one on are drawn open', async ({ page }) => {
    await openPage(page, '/components/shell/admin');

    const menu = page.getByTestId('adminNavigation');
    await expect(menu).toBeHidden();
    await page.getByRole('link', { name: 'Show the menu' }).click();
    await expect(menu.getByRole('link', { name: 'People', exact: true })).toBeVisible();
    await page.getByRole('link', { name: 'Hide the menu' }).click();
    await expect(menu).toBeHidden();

    const filters = page.getByTestId('filters');
    await expect(filters.getByRole('link', { name: /Filters/ })).toBeVisible();
    await expect(filters.getByRole('form', { name: 'Filter the sample list' })).toBeVisible();
    await expect(filters.getByRole('radio', { name: 'Current' })).toBeChecked();
});
