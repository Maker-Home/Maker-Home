// The admin screens for sign-in sessions, driven as a person does (docs/design.md SEC-21, API-18, D188,
// SEC-61): this browser listed among the sessions, a personal token made through a fresh proof and shown
// once, revoking it, resetting another person's second factor, a reset refused for a person who has
// none, and signing out everywhere. The person's own sessions are not an entry of the admin menu: the
// account menu's "Sign-in and security" is their way in from every area, and the page keeps its address.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, menuLink, menuOffers, openAdminPage, PASSWORD, signInAsAdmin } from '../adminSession.js';

test('this browser is listed, a token is made and shown once, and revoked', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/sessions' });
    const name = `Calendar script ${Date.now()}`;

    await openAdminPage(page, '/admin/sessions');
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
    await page.getByLabel('What it is for').fill(name);
    await page.getByRole('button', { name: 'Make the token' }).click();
    await giveFreshProof(page, admin);

    const token = await page.getByLabel('The token').inputValue();
    expect(token.length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'I have copied it' }).click();
    expect(await page.content()).not.toContain(token);
    await page.getByTestId('personalTokens').getByRole('row').filter({ hasText: name }).locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Revoke it' }).click();
    await expect(page.getByTestId('done')).toHaveText('The token was revoked. It no longer works.');
    await expect(page.getByTestId('personalTokens')).not.toContainText(name);
});

test('the admin menu offers second factor resets and not the person\'s own sessions, which the account menu leads to', async ({ page, request }) => {
    await signInAsAdmin(page, request);

    expect(await menuOffers(page, 'Sign-in sessions')).toBe(0);
    await (await menuLink(page, 'Reset a second factor')).click();
    await expect(page).toHaveURL(/\/admin\/sessions\/secondFactorResets$/);
    await expect(page.getByTestId('adminNavigation').getByRole('link', { name: 'Reset a second factor', exact: true })).toHaveAttribute('aria-current', 'page');

    const account = page.getByTestId('accountMenu');
    await account.locator('summary').click();
    await account.getByTestId('signInAndSecurity').click();
    await expect(page).toHaveURL(/\/portal\/security\/signIn$/);
    await openAdminPage(page, '/admin/sessions');
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
});

test('an admin resets another person\'s second factor through a fresh proof', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/sessions/secondFactorResets' });
    const other = await runFixture(request, 'securityScreens', 'systemAdmin', { password: PASSWORD });

    await openAdminPage(page, `/admin/sessions/secondFactorResets?search=${encodeURIComponent(other.name)}`);
    await page.getByTestId('peopleFound').locator('summary', { hasText: 'Reset the second factor' }).first().click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Reset it' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toContainText('The second factor was reset.');
});

test('a person who has no second factor is found and offered no reset', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/sessions/secondFactorResets' });
    const member = await runFixture(request, 'securityScreens', 'member', { password: PASSWORD });

    // The API refuses such a reset (noSecondFactor); the page reads that the person has none and offers none.
    await openAdminPage(page, `/admin/sessions/secondFactorResets?search=${encodeURIComponent(member.name)}`);
    const found = page.getByTestId('peopleFound');
    await expect(found.getByTestId('personFound')).toHaveCount(1);
    await expect(found.getByTestId('personFound')).toContainText(member.name);
    await expect(found).toContainText('No second factor to reset');
    await expect(found.locator('summary', { hasText: 'Reset the second factor' })).toHaveCount(0);
});

test('signing out everywhere signs this browser out', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/sessions' });

    await page.getByTestId('endAll').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Sign out everywhere' }).click();

    await expect(page.getByTestId('publicNavigation')).toBeVisible();
    await page.goto('/admin/sessions');
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();
});
