// A queue's settings (docs/design.md QUE-3, QUE-4), on a desktop: opened in a modal over the menu's list
// of every queue, the roles that work it ticked and its posting chosen, saved, and read back; then put back
// as they were, so the spec leaves nothing changed. The save acts in place (docs/codingStandards.md, Pages;
// public/assets/parts.js): a mark set on the window survives it, so the list was not loaded again, the
// modal closes into the list redrawn, and a notice says what was done.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a queue is given to a role and posts each new item, and is put back', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/queues');
    await page.getByTestId('queueSettingsList').getByRole('link', { name: 'Unreachable' }).click();
    // The settings open in a modal over the list, and the address stays the list's.
    const modal = page.getByRole('dialog', { name: 'Unreachable: settings' });
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/queues$/);

    const form = modal.getByTestId('queueSettingsForm');
    // A role not yet ticked is ticked, so the save never takes the queue from every role, which asks a
    // confirm of its own (queueNoRole.spec.js).
    const role = await form.getByRole('checkbox', { checked: false }).first().getAttribute('value');
    const box = (within) => within.locator(`input[name="roleIds[]"][value="${role}"]`);
    const wasPosting = await form.getByRole('radio', { checked: true }).getAttribute('value');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    try {
        await box(form).check();
        await form.getByLabel('Each new item', { exact: true }).check();
        await form.getByRole('button', { name: 'Save the settings' }).click();

        await expect(modal).toBeHidden();
        await expect(page.getByTestId('notice').filter({ hasText: 'The list\'s settings were saved.' })).toBeVisible();
        await expect(page.getByTestId('queueSettings-unreachable')).toContainText('Sends each new item');
        expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
        await expect(page).toHaveURL(/\/admin\/queues$/);
        // The page passed its checks above; it is opened again only to read what was saved.
        await page.goto('/admin/queues/unreachable/settings');
        await expect(box(page.getByTestId('queueSettingsForm'))).toBeChecked();
        await expect(page.getByTestId('queueSettingsForm').getByLabel('Each new item', { exact: true })).toBeChecked();
    } finally {
        await page.goto('/admin/queues/unreachable/settings');
        const again = page.getByTestId('queueSettingsForm');
        await box(again).uncheck();
        await again.locator(`input[name="mode"][value="${wasPosting}"]`).check();
        await again.getByRole('button', { name: 'Save the settings' }).click();
        // A queue that had no role before is put back to none through its confirm.
        await expect(page.getByTestId('notices').getByTestId('notice').or(page.getByTestId('confirmNoRole'))).toBeVisible();
        if (await page.getByTestId('confirmNoRole').isVisible()) {
            await page.getByTestId('confirmNoRole').getByRole('button', { name: 'Save with no role' }).click();
        }
        await expect(page.getByTestId('notices').getByTestId('notice')).toBeVisible();
    }
});
