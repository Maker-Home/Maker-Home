// The permissions component on the real screens: its script starts on a form opened in a modal (New
// role), so the toolbar shows and a cell's box is enabled, not drawn as it is without script.

import { openAdminPage, signInAsAdmin } from '../adminSession.js';
import { expect, test } from '../../helpers/watch.js';

test('New role, opened in a modal, draws the component with its script started', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/roles' });
    await openAdminPage(page, '/admin/roles');

    await page.getByTestId('newRole').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByTestId('rolePermissions')).toHaveClass(/mh-perms--scripted/);
    await expect(dialog.getByTestId('rolePermissionsSearch')).toBeVisible();

    await dialog.getByTestId('rolePermissionsSearch').fill('profile fields');
    await expect(dialog.locator('[data-mh-perms-row]').filter({ hasText: 'Profile fields' }).first()).toBeVisible();
});

for (const width of [1600, 390]) {
}
