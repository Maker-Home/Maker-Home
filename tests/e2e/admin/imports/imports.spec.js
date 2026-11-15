// The imports, driven as an admin does (docs/design.md MIG-3, R575): they stand on the page of the plugin
// that is the import source, so the admin menu has no entry of their own, and their old address answers
// as not found. Every page passes the shared checks under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

test('the menu offers the plugins and no imports of their own', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, '/admin/plugins');

    await expect(page.getByRole('link', { name: 'Plugins', exact: true }).first()).toBeVisible();
    await expect(page.getByRole('link', { name: 'Imports', exact: true })).toHaveCount(0);
});

test('the old address of the imports answers as not found', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

    const answer = await page.goto('/admin/imports');

    expect(answer?.status()).toBe(404);
});
