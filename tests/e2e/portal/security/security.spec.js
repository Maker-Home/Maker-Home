// The portal's page of where a person is signed in, on a phone (docs/design.md POR-16, SEC-21, API-18):
// this browser listed among the others by a short name, a personal token made through the dialog that
// confirms it is you, shown once and revoked, the strip of tabs it shares with how you sign in, and
// signing out everywhere through an "are you sure" box, with script and without.

import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { KEPT, answerReauthenticationWithPassword, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('this browser is listed, a token is made through a reauthentication, shown once and revoked', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/security');
    const name = `Door script ${Date.now()}`;

    await openPortalPage(page, '/portal/security');
    await expect(page.getByRole('heading', { level: 1, name: 'Where you are signed in' })).toBeVisible();
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
    await expect(page.getByTestId('signInSessions')).not.toContainText('Mozilla/5.0');
    await page.getByLabel('What it is for').fill(name);
    await page.getByRole('button', { name: 'Create the token' }).click();
    await answerReauthenticationWithPassword(page);

    const token = await page.getByLabel('The token').inputValue();
    expect(token.length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'Back to your personal access tokens' }).click();
    expect(await page.content()).not.toContain(token);
    await page.getByTestId('personalTokens').getByRole('button', { name: `Revoke ${name}` }).click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The token was revoked. It no longer works.');
    await expect(page.getByTestId('personalTokens')).not.toContainText(name);
});

test('the pages of sign-in and security share a strip of tabs that leads each to the other', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/security');

    await openPortalPage(page, '/portal/security');
    const tabs = page.getByTestId('securityTabs');
    await expect(tabs.getByRole('link', { name: 'Where you are signed in' })).toHaveAttribute('aria-current', 'page');
    await tabs.getByRole('link', { name: 'How you sign in' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/portal/security/signIn`));
    await expect(page.getByTestId('signInSecurity')).toBeVisible();
    await expect(page.getByTestId('securityTabs').getByRole('link', { name: 'How you sign in' })).toHaveAttribute('aria-current', 'page');
    await page.getByRole('link', { name: 'Your second factors' }).click();
    await expect(page.getByTestId('secondFactors')).toBeVisible();
    await expect(page.getByTestId('securityTabs').getByRole('link', { name: 'How you sign in' })).toHaveAttribute('aria-current', 'page');
    await expect(page.getByTestId('securityTabs').getByRole('link', { name: 'Personal access tokens' })).toHaveCount(0);
    await page.getByTestId('securityTabs').getByRole('link', { name: 'Where you are signed in' }).click();
    await expect(page.getByTestId('personalTokens')).toBeVisible();
});

test('signing out everywhere signs this browser out and forgets what the phone kept', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');
    await expect.poll(() => page.evaluate((key) => window.localStorage.getItem(key), KEPT)).not.toBeNull();

    await openPortalPage(page, '/portal/security');
    await page.getByTestId('endAll').locator('summary').click();
    await page.getByRole('dialog').getByRole('button', { name: 'Sign out everywhere' }).click();

    await expect(page.getByTestId('signInLink')).toBeVisible();
    expect(await page.evaluate((key) => window.localStorage.getItem(key), KEPT)).toBeNull();
    await page.goto('/portal/security');
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('signing out everywhere opens in place and asks once', async ({ page, request }) => {
        await signInAsPortalMember(page, request, '/portal/security');

        await openPortalPage(page, '/portal/security');
        const box = page.getByTestId('endAll');
        await box.locator('summary').click();
        await expect(box.getByRole('link', { name: 'Stay signed in' })).toBeVisible();
        await box.getByRole('button', { name: 'Sign out everywhere' }).click();

        await expect(page.getByTestId('signInLink')).toBeVisible();
    });
});
