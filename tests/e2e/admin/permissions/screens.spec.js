// The permissions component on the real screens: its script starts on a form opened in a modal (New role)
// and again on a part redrawn in place (a certification's card after its permissions are saved), so the
// toolbar shows and a cell's box is enabled, not drawn as it is without script. A permission's sentence is
// never page text: its information mark shows it on hover, on focus and on a tap, on a phone too.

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

test('a certification\'s card, redrawn in place after its permissions are saved, is started again', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/certifications' });
    await openAdminPage(page, '/admin/certifications');
    await page.locator('a[href*="/admin/certifications/"]').first().click();

    await page.getByTestId('editCertificationPermissions').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByTestId('certificationPermissionsGrid')).toHaveClass(/mh-perms--scripted/);
    await dialog.getByRole('button', { name: /Review/ }).click();
    await page.getByRole('dialog').getByRole('button', { name: /Save/ }).click();

    await expect(page.getByTestId('certificationGivesPermissions')).toHaveClass(/mh-perms--scripted/);
});

for (const width of [1600, 390]) {
    test(`a permission's sentence shows from its information mark, at ${width} wide`, async ({ page, request }) => {
        await page.setViewportSize({ width, height: 900 });
        await signInAsAdmin(page, request, { path: '/admin/roles' });
        await openAdminPage(page, '/admin/roles');
        await page.getByTestId('newRole').click();
        const dialog = page.getByRole('dialog');
        const mark = dialog.locator('[data-mh-perms-info-mark]').first();
        const hint = dialog.locator('[data-mh-perms-info] [role="tooltip"]').first();

        await expect(mark).toBeVisible();
        await expect(hint).toBeHidden();
        await mark.click();
        await expect(hint).toBeVisible();
        await expect(mark).toHaveAttribute('aria-expanded', 'true');
        await dialog.getByTestId('rolePermissionsSearch').click();
        await expect(mark).toHaveAttribute('aria-expanded', 'false');
    });
}
