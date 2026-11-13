// The admin screens for sign-in sessions, driven as a person does (docs/design.md SEC-21, API-18, D188,
// SEC-61): this browser listed among the sessions, a personal token made through a fresh proof and shown
// once, revoking it, resetting another person's second factor, and signing out everywhere.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, openAdminPage, PASSWORD, signInAsAdmin } from '../roles/adminScreens.js';

test('this browser is listed, a token is made and shown once, and revoked', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, '/admin/sessions');
    const name = `Calendar script ${Date.now()}`;

    await openAdminPage(page, '/admin/sessions');
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
    await page.getByLabel('What it is for').fill(name);
    await page.getByRole('button', { name: 'Make the token' }).click();
    await giveFreshProof(page, admin.authenticatorSecret);

    const token = await page.getByLabel('The token').inputValue();
    expect(token.length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'Back to your sessions' }).click();
    expect(await page.content()).not.toContain(token);
    await page.getByTestId('personalTokens').getByRole('button', { name: `Revoke ${name}` }).click();
    await expect(page.getByTestId('done')).toHaveText('The token was revoked. It no longer works.');
    await expect(page.getByTestId('personalTokens')).not.toContainText(name);
});

test('an admin resets another person\'s second factor through a fresh proof', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, '/admin/sessions/secondFactorResets');
    const other = await runFixture(request, 'securityScreens', 'systemAdmin', { password: PASSWORD });

    await openAdminPage(page, `/admin/sessions/secondFactorResets?search=${encodeURIComponent(other.address)}`);
    await page.getByTestId('peopleFound').getByRole('button', { name: /Reset the second factor/ }).first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'Reset' }).click();
    await giveFreshProof(page, admin.authenticatorSecret);

    await expect(page.getByTestId('done')).toContainText('The second factor was reset.');
});

test('signing out everywhere signs this browser out', async ({ page, request }) => {
    await signInAsAdmin(page, request, '/admin/sessions');

    await page.getByRole('button', { name: 'Sign out everywhere' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Sign out everywhere' }).click();

    await expect(page.getByTestId('publicNavigation')).toBeVisible();
    await page.goto('/admin/sessions');
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();
});
