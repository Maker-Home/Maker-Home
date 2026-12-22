// The plans screens (docs/design.md MEM-3, MEM-6, D238, D317), on a desktop: a plan changed on its page
// by the head's Save, in place, with the people on it one press away.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

test('a plan is changed on its page by the head\'s Save, in place, and the people on it are one press away', async ({ page, request }) => {
    const plan = await runFixture(request, 'adminScreens', 'plan');

    await openPage(page, `/admin/plans/${plan.publicId}`);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    const form = page.getByTestId('planForm');
    const save = page.getByTestId('recordHead').getByTestId('save');
    await expect(save).toBeDisabled();
    await form.getByLabel('Price', { exact: true }).fill('31.00');
    await expect(page.getByTestId('unsavedChanges')).toHaveText('Unsaved changes');
    await save.click();
    // Save acts in place: the page is not loaded again, and a notice says it.
    await expect(page.getByTestId('notice').filter({ hasText: 'Plan saved' })).toBeVisible();
    await expect(form.getByLabel('Price', { exact: true })).toHaveValue('31.00');
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);

    await page.getByTestId('planMemberships').click();
    await expect(page).toHaveURL(new RegExp(`/admin/people\\?planId=${plan.publicId}$`));
    await expect(page.getByTestId('noPeople')).toContainText('No results.');

    // A status picked is sent with the plan by the bar's one Apply.
    const status = page.getByTestId('pill-status');
    await status.locator('summary').click();
    await status.getByLabel('Lapsed').check();
    await page.getByTestId('apply').click();
    await expect(page).toHaveURL(new RegExp(`status=lapsed&planId=${plan.publicId}$`));
    await expect(page.getByTestId('pill-status').locator('summary')).toHaveText('Status: Lapsed');
    await page.getByRole('link', { name: 'Show everyone' }).click();
    await expect(page).toHaveURL(/\/admin\/people$/);
});
