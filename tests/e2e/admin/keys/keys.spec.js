// The admin screens for integration keys, driven as an admin does (docs/design.md API-22, PRM-12, API-17):
// making a key in a modal over the list, which closes for the reauthentication, with the key's value shown
// once on a whole page and on no later page; changing it in a modal over its page; replacing it with a
// new value shown once, and revoking it, each from an "are you sure" box; a key's state and what it holds
// now; this site's own key, whose page and boxes say that replacing or revoking it stops the site; the
// list filtered by links and stacked at 360 pixels; and with script off, each form a page of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, openAdminPage, signInAsAdmin } from '../adminSession.js';

test('a key is made in a modal, which closes for the reauthentication, and its value is shown once on a page of its own', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/keys' });
    const name = `Door reader ${Date.now()}`;
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/keys');
    await page.getByTestId('newKey').click();
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/keys$/);
    await modal.getByLabel('Name', { exact: true }).fill(name);
    await modal.getByRole('checkbox', { name: /^Read the roles/ }).check();
    await modal.getByRole('button', { name: 'Make the key' }).click();
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await expect(modal).toBeHidden();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('shownOnce')).toBeVisible();
    await expect(modal).toBeHidden();
    const value = await page.getByLabel('The key').inputValue();
    expect(value).toMatch(/^mhk_/);
    await page.getByRole('link', { name: 'Go to the key' }).click();
    await expect(page.getByTestId('keyPermissions')).toContainText('Read the roles');
    expect(await page.content()).not.toContain(value);
    await openAdminPage(page, '/admin/keys');
    await expect(page.getByTestId('integrationKeys')).toContainText(name);
});

test('a key is changed in a modal, replaced with a value shown once, and revoked', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/keys' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await page.getByTestId('changeKey').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Warn if not used for (seconds)').fill('600');
    await modal.getByRole('button', { name: 'Save the key' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice')).toHaveText('The key was changed.');
    await expect(page.getByTestId('keyEvery')).toHaveText('600 seconds');

    await page.getByTestId('replaceKey').locator('summary').click();
    await expect(modal).toBeVisible();
    await modal.getByRole('button', { name: 'Replace' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('shownOnce')).toBeVisible();
    await expect(page.getByLabel('The key')).toHaveValue(/^mhk_/);

    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await page.getByTestId('revokeKey').locator('summary').click();
    await modal.getByRole('button', { name: 'Revoke' }).click();
    // Revoking asks for a recent reauthentication, and the replacement just gave one; a slower run is asked again,
    // with the dialog drawn over the key as it stood.
    await expect(page.getByTestId('confirmDialog').or(page.getByTestId('keyState').filter({ hasText: 'Revoked' }))).toBeVisible();
    if ((await page.getByTestId('confirmDialog').count()) > 0) {
        await answerReauthentication(page, admin);
    }
    await expect(page.getByTestId('keyFacts')).toContainText('Revoked');
    await expect(page.getByTestId('keyState')).toContainText('Revoked');
    await expect(page.getByTestId('replaceKey')).toHaveCount(0);
    await expect(page.getByTestId('changeKey')).toHaveCount(0);
});

test('a key shows how it stands, what it holds now and its unusual uses', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/keys' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');

    await openAdminPage(page, `/admin/keys/${key.publicId}`);

    await expect(page.getByTestId('keyState')).toHaveText('Active');
    await expect(page.getByTestId('keyPermissionsHeld')).toContainText('Read the roles');
    await expect(page.getByTestId('keyUnusualUses')).toContainText('No unusual activity recently.');
    await expect(page.getByTestId('keyMaker').getByRole('link')).toBeVisible();
    await checkAccessibility(page);
});

test('this site\'s own key says on its page and in both boxes that replacing or revoking it stops the site', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/keys' });
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/keys');
    const own = page.getByTestId('integrationKeys').getByRole('link', { name: 'Reference frontend', exact: true });
    for (let pages = 0; pages < 20 && (await own.count()) === 0; pages += 1) {
        await page.getByTestId('nextPage').click();
        await expect(page.getByTestId('integrationKeys')).toBeVisible();
    }
    await own.first().click();

    await expect(page.getByTestId('ownKey')).toBeVisible();
    await page.getByTestId('revokeKey').locator('summary').click();
    await expect(modal.getByTestId('ownKeyRevokeWarning')).toBeVisible();
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();
    await page.getByTestId('replaceKey').locator('summary').click();
    await expect(modal.getByTestId('ownKeyReplaceWarning')).toBeVisible();
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();
    await openAdminPage(page, '/admin/sessions');
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
});

test('the keys are filtered by links, and at 360 pixels the list stacks and nothing scrolls sideways', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/keys' });
    await runFixture(request, 'securityScreens', 'integrationKey');
    const filters = page.getByTestId('keyFilters');

    await openAdminPage(page, '/admin/keys');
    await filters.getByRole('link', { name: 'Not revoked' }).click();
    await expect(page).toHaveURL(/\/admin\/keys\?revoked=no$/);
    await expect(filters.getByRole('link', { name: 'Not revoked' })).toHaveAttribute('aria-current', 'true');
    await filters.getByRole('link', { name: 'Every key' }).click();
    await expect(page).toHaveURL(/\/admin\/keys$/);

    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await openAdminPage(page, '/admin/keys');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(NARROWEST);
    await checkAccessibility(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('New key and Change open the forms as pages of their own', async ({ page, request }) => {
        await signInAsAdmin(page, request, { path: '/admin/keys' });
        const key = await runFixture(request, 'securityScreens', 'integrationKey');

        await page.goto('/admin/keys');
        await page.getByTestId('newKey').click();
        await expect(page).toHaveURL(/\/admin\/keys\/new$/);
        await expect(page.getByRole('button', { name: 'Make the key' })).toBeVisible();

        await page.goto(`/admin/keys/${key.publicId}`);
        await page.getByTestId('changeKey').click();
        await expect(page).toHaveURL(new RegExp(`/admin/keys/${key.publicId}/edit$`));
        await page.getByLabel('Warn if not used for (seconds)').fill('900');
        await page.getByRole('button', { name: 'Save the key' }).click();
        await expect(page).toHaveURL(new RegExp(`/admin/keys/${key.publicId}$`));
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The key was changed.');
        await page.getByTestId('revokeKey').locator('summary').click();
        await expect(page.getByTestId('revokeKey').getByRole('button', { name: 'Revoke' })).toBeVisible();
    });
});
