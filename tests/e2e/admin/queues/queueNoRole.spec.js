// A queue given to no role (docs/design.md QUE-3, D155), on a desktop: with every role unticked the save
// is first shown on a confirm that names the queue and says nobody will see its items; confirmed, the
// settings page and the list of queues say so as they re-render. The roles are put back as they were.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a queue is given to no role only after a confirm that says nobody will see its items', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/queues/goneQuiet/settings');
    const form = page.getByTestId('queueSettingsForm');
    const ticked = [];
    for (const box of await form.getByRole('checkbox', { checked: true }).all()) {
        ticked.push(await box.getAttribute('value'));
    }

    try {
        for (const value of ticked) {
            await form.locator(`input[name="roleIds[]"][value="${value}"]`).uncheck();
        }
        await form.getByRole('button', { name: 'Save the settings' }).click();

        const confirm = page.getByTestId('confirmNoRole');
        await expect(confirm).toContainText('nobody will see the items in Gone quiet');
        await expect(page.getByRole('heading', { name: 'Leave Gone quiet with no role?' })).toBeVisible();
        await confirm.getByRole('button', { name: 'Save with no role' }).click();

        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The queue\'s settings were saved.');
        await expect(page.getByTestId('givenToNoRole')).toBeVisible();
        await openPage(page, '/admin/queues');
        await expect(page.getByTestId('queueSettings-goneQuiet').getByTestId('givenToNoRole')).toBeVisible();
    } finally {
        await page.goto('/admin/queues/goneQuiet/settings');
        const again = page.getByTestId('queueSettingsForm');
        for (const value of ticked) {
            await again.locator(`input[name="roleIds[]"][value="${value}"]`).check();
        }
        await again.getByRole('button', { name: 'Save the settings' }).click();
        // A queue that had no role before is put back to none through its confirm.
        await expect(page.getByTestId('notices').getByTestId('notice').or(page.getByTestId('confirmNoRole'))).toBeVisible();
        if (await page.getByTestId('confirmNoRole').isVisible()) {
            await page.getByTestId('confirmNoRole').getByRole('button', { name: 'Save with no role' }).click();
        }
        await expect(page.getByTestId('notices').getByTestId('notice')).toBeVisible();
    }
});
