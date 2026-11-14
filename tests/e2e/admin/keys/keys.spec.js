// The admin screens for integration keys, driven as an admin does (docs/design.md API-22, PRM-12, API-17):
// making a key through a fresh proof, its value shown once and on no later page, changing it, replacing it
// with a new value shown once, and revoking it; a key's state and what it holds now; and this site's own
// key, whose page and dialogs say that replacing or revoking it stops the site.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, openAdminPage, signInAsAdmin } from '../adminSession.js';

test('a key is made through a fresh proof and its value is shown once', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/keys' });
    const name = `Door reader ${Date.now()}`;

    await openAdminPage(page, '/admin/keys/new');
    await page.getByLabel('Name', { exact: true }).fill(name);
    await page.getByRole('checkbox', { name: /system\.role\.view/ }).check();
    await page.getByRole('button', { name: 'Make the key' }).click();
    await giveFreshProof(page, admin);

    const value = await page.getByLabel('The key').inputValue();
    expect(value).toMatch(/^mhk_/);
    await page.getByRole('link', { name: 'Go to the key' }).click();
    await expect(page.getByTestId('keyFacts')).toContainText('system.role.view');
    expect(await page.content()).not.toContain(value);
    await openAdminPage(page, '/admin/keys');
    await expect(page.getByTestId('integrationKeys')).toContainText(name);
});

test('a key is changed, replaced with a value shown once, and revoked', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/keys' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await page.getByLabel('Expected to call at least every (seconds)').fill('600');
    await page.getByRole('button', { name: 'Save the key' }).click();
    await expect(page.getByTestId('done')).toHaveText('The key was changed.');
    await expect(page.getByLabel('Expected to call at least every (seconds)')).toHaveValue('600');

    await page.getByRole('button', { name: 'Replace the key' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Replace' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('shownOnce')).toBeVisible();
    await expect(page.getByLabel('The key')).toHaveValue(/^mhk_/);

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await page.getByRole('button', { name: 'Revoke the key' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Revoke' }).click();
    // Revoking asks for a recent proof, and the replacement just gave one; a slower run is asked again,
    // with the dialog drawn over the key as it stood.
    await expect(page.getByTestId('confirmDialog').or(page.getByTestId('keyState').filter({ hasText: 'Revoked' }))).toBeVisible();
    if ((await page.getByTestId('confirmDialog').count()) > 0) {
        await giveFreshProof(page, admin);
    }
    await expect(page.getByTestId('keyFacts')).toContainText('Revoked');
    await expect(page.getByTestId('keyState')).toContainText('Revoked');
    await expect(page.getByRole('button', { name: 'Replace the key' })).toHaveCount(0);
    await expect(page.getByTestId('changeKeyForm')).toHaveCount(0);
});

test('a key shows how it stands, what it holds now and its unusual uses', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/keys' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);

    await expect(page.getByTestId('keyState')).toHaveText('Working');
    await expect(page.getByTestId('keyPermissionsHeld')).toContainText('system.role.view');
    await expect(page.getByTestId('keyUnusualUses')).toContainText('No unusual use of this key was counted lately.');
    await expect(page.getByTestId('keyMaker').getByRole('link')).toBeVisible();
});

test('this site\'s own key says on its page and in both dialogs that replacing or revoking it stops the site', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/keys' });

    await openAdminPage(page, '/admin/keys');
    const own = page.getByTestId('integrationKeys').getByRole('link', { name: 'Reference frontend', exact: true });
    for (let pages = 0; pages < 20 && (await own.count()) === 0; pages += 1) {
        await page.getByTestId('nextPage').click();
        await expect(page.getByTestId('integrationKeys')).toBeVisible();
    }
    await own.first().click();

    await expect(page.getByTestId('ownKey')).toBeVisible();
    await page.getByRole('button', { name: 'Revoke the key' }).click();
    await expect(page.getByRole('dialog').getByTestId('ownKeyRevokeWarning')).toBeVisible();
    await page.getByRole('dialog').getByRole('button', { name: 'Keep it' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await page.getByRole('button', { name: 'Replace the key' }).click();
    await expect(page.getByRole('dialog').getByTestId('ownKeyReplaceWarning')).toBeVisible();
    await page.getByRole('dialog').getByRole('button', { name: 'Keep it' }).click();
    await openAdminPage(page, '/admin/sessions');
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
});
