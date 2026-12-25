// The new hardware's page, driven as an admin does: choosing Legacy reader disables Badge in place and
// leaves the access card, with the line that says why (ACC-24, HW-4, ADM-16).

import { expect, test } from '../../helpers/watch.js';
import { openAdminPage } from '../adminSession.js';

test('choosing Legacy reader disables Badge in place and leaves the access card', async ({ page }) => {
    await openAdminPage(page, '/admin/hardware/new');
    const form = page.getByTestId('hardwareForm');

    await form.getByRole('radio', { name: 'Legacy reader' }).check();

    await expect(form.getByLabel('Badge')).toBeDisabled();
    await expect(form.getByLabel('Access card')).toBeEnabled();
    await expect(form.getByText('A legacy reader reads access cards only.').first()).toBeVisible();
    await expect(page.getByTestId('newHardwareSettingslegacyReader')).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/hardware\/new$/);
});
