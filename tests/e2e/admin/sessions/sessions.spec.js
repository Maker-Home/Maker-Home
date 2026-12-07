// The admin screens for sign-in sessions (docs/design.md SEC-21, API-18, D188): neither the person's own
// sessions nor a reset of a second factor is an entry of the admin menu, since the account menu's
// "Sign-in and security" leads to one's own sessions from every area; and signing out everywhere signs this
// browser out.

import { expect, test } from '../../helpers/watch.js';
import { menuOffers, openAdminPage, signInAsAdmin } from '../adminSession.js';

test('the admin menu offers no page for a reset and not the person\'s own sessions, which the account menu leads to', async ({ page, request }) => {
    await signInAsAdmin(page, request);

    expect(await menuOffers(page, 'Sign-in sessions')).toBe(0);
    expect(await menuOffers(page, 'Reset a second factor')).toBe(0);

    const account = page.getByTestId('accountMenu');
    await account.locator('summary').click();
    await account.getByTestId('signInAndSecurity').click();
    await expect(page).toHaveURL(/\/portal\/security\/signIn$/);
    await openAdminPage(page, '/admin/sessions');
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
});

test('signing out everywhere signs this browser out', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/sessions' });

    await page.getByTestId('endAll').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Sign out everywhere' }).click();

    await expect(page.getByTestId('publicNavigation')).toBeVisible();
    await page.goto('/admin/sessions');
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();
});
