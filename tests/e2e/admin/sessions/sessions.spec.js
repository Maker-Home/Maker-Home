// The admin screens for sign-in sessions, driven as a person does (docs/design.md SEC-21, API-18, D188,
// SEC-61, D238): this browser listed among the sessions, a personal token made through a reauthentication and
// shown once, revoking it in place with no load of the page, resetting another person's second factor from that person's page, no reset
// offered for a person who has none, and signing out everywhere. Neither the person's own sessions nor
// the reset is an entry of the admin menu: the account menu's "Sign-in and security" is the way to one's
// own sessions from every area, and the page keeps its address.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, menuOffers, openAdminPage, PASSWORD, signInAsAdmin } from '../adminSession.js';

test('this browser is listed, a token is made and shown once, and revoked', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/sessions' });
    const name = `Calendar script ${Date.now()}`;

    await openAdminPage(page, '/admin/sessions');
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
    await page.getByLabel('What it is for').fill(name);
    await page.getByRole('button', { name: 'Make the token' }).click();
    await answerReauthentication(page, admin);

    const token = await page.getByLabel('The token').inputValue();
    expect(token.length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'I have copied it' }).click();
    expect(await page.content()).not.toContain(token);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('personalTokens').getByRole('row').filter({ hasText: name }).locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Revoke it' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The token was revoked. It no longer works.' })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await expect(page.getByTestId('personalTokens')).not.toContainText(name);
});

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

test('an admin resets another person\'s second factor from that person\'s page through a reauthentication', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request);
    const other = await runFixture(request, 'securityScreens', 'systemAdmin', { password: PASSWORD });
    const personPath = `/admin/people/${other.person.public_id}`;

    await openAdminPage(page, personPath);
    await page.getByTestId('resetSecondFactor').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Reset' }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('The second factor was reset.');
    await expect(page).toHaveURL(new RegExp(`${personPath}$`));
});

test('a person who has no second factor is offered no reset on their page', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const member = await runFixture(request, 'securityScreens', 'member', { password: PASSWORD });

    await openAdminPage(page, `/admin/people/${member.person.public_id}`);
    await expect(page.getByRole('heading', { level: 1 })).toContainText(member.name);
    await expect(page.getByTestId('resetSecondFactor')).toHaveCount(0);
});

test('signing out everywhere signs this browser out', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/sessions' });

    await page.getByTestId('endAll').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Sign out everywhere' }).click();

    await expect(page.getByTestId('publicNavigation')).toBeVisible();
    await page.goto('/admin/sessions');
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();
});
