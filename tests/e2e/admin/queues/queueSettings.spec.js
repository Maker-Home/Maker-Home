// A queue's settings (docs/design.md QUE-3, QUE-4), on a desktop: reached from the menu's list of every
// queue, the roles that work it ticked and its posting chosen, saved, and read back from the page as it
// re-rendered; then put back as they were, so the spec leaves nothing changed.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a queue is given to a role and posts each new item, and is put back', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/queues');
    await page.getByTestId('queueSettingsList').getByRole('link', { name: 'Unreachable' }).click();
    await expect(page).toHaveURL(/\/admin\/queues\/unreachable\/settings$/);
    await openPage(page, '/admin/queues/unreachable/settings');

    const form = page.getByTestId('queueSettingsForm');
    const roles = form.getByRole('checkbox');
    await expect(roles.first()).toBeVisible();
    const wasTicked = await roles.first().isChecked();
    const wasPosting = await form.getByRole('radio', { checked: true }).getAttribute('value');

    try {
        await roles.first().setChecked(!wasTicked);
        await form.getByLabel('Posts each new item').check();
        await form.getByRole('button', { name: 'Save the settings' }).click();

        await expect(page.getByTestId('done')).toHaveText('The queue\'s settings were saved.');
        // The page passed its checks above; it is opened again only to read what was saved.
        await page.goto('/admin/queues/unreachable/settings');
        await expect(page.getByTestId('queueSettingsForm').getByRole('checkbox').first()).toBeChecked({ checked: !wasTicked });
        await expect(page.getByTestId('queueSettingsForm').getByLabel('Posts each new item')).toBeChecked();
    } finally {
        await page.goto('/admin/queues/unreachable/settings');
        const again = page.getByTestId('queueSettingsForm');
        await again.getByRole('checkbox').first().setChecked(wasTicked);
        await again.locator(`input[name="mode"][value="${wasPosting}"]`).check();
        await again.getByRole('button', { name: 'Save the settings' }).click();
        await expect(page.getByTestId('done')).toBeVisible();
    }
});
