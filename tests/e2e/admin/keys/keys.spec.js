// The admin screens for integration keys, driven as an admin does (docs/design.md API-22, PRM-12): making
// a key through a fresh proof, its value shown once and on no later page, changing it, replacing it with a
// new value shown once, and revoking it.

import { runFixture } from '../../helpers/fixtures.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, openAdminPage, signInAsAdmin } from '../roles/adminScreens.js';

test('a key is made through a fresh proof and its value is shown once', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, '/admin/keys');
    const name = `Door reader ${Date.now()}`;

    await openAdminPage(page, '/admin/keys/new');
    await page.getByLabel('Name').fill(name);
    await page.getByRole('checkbox', { name: /system\.role\.view/ }).check();
    await page.getByRole('button', { name: 'Make the key' }).click();
    await giveFreshProof(page, admin.authenticatorSecret);

    const value = await page.getByLabel('The key').inputValue();
    expect(value).toMatch(/^mhk_/);
    await page.getByRole('link', { name: 'Go to the key' }).click();
    await expect(page.getByTestId('keyFacts')).toContainText('system.role.view');
    expect(await page.content()).not.toContain(value);
    await openAdminPage(page, '/admin/keys');
    await expect(page.getByTestId('integrationKeys')).toContainText(name);
});

test('a key is changed, replaced with a value shown once, and revoked', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, '/admin/keys');
    const key = await runFixture(request, 'securityScreens', 'integrationKey');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await page.getByLabel('Expected to call at least every (seconds)').fill('600');
    await page.getByRole('button', { name: 'Save the key' }).click();
    await expect(page.getByTestId('done')).toHaveText('The key was changed.');
    await expect(page.getByLabel('Expected to call at least every (seconds)')).toHaveValue('600');

    await page.getByRole('button', { name: 'Replace the key' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Replace' }).click();
    await giveFreshProof(page, admin.authenticatorSecret);
    await expect(page.getByTestId('shownOnce')).toBeVisible();
    await expect(page.getByLabel('The key')).toHaveValue(/^mhk_/);

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await page.getByRole('button', { name: 'Revoke the key' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Revoke' }).click();
    // Revoking asks for a recent proof, and the replacement just gave one; a slower run is asked again.
    await page.waitForLoadState();
    if (page.url().startsWith(`${stage.frontendUrl}/freshProof/`)) {
        await giveFreshProof(page, admin.authenticatorSecret);
    }
    await expect(page.getByTestId('keyFacts')).toContainText('Revoked');
});
