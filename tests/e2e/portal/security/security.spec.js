// The portal's security page, on a phone (docs/design.md POR-16, SEC-21, API-18): this browser listed
// among the sessions, a personal token made through the dialog that confirms it is you and shown once,
// revoking it, the way to the frontend's own sign-in security pages, and signing out everywhere.

import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { KEPT, giveFreshProofWithPassword, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('this browser is listed, a token is made through a fresh proof, shown once and revoked', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/security');
    const name = `Door script ${Date.now()}`;

    await openPortalPage(page, '/portal/security');
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
    await expect(page.getByRole('link', { name: 'Change how you sign in' })).toHaveAttribute('href', `${stage.frontendUrl}/signInAndSecurity?returnTo=%2Fportal%2Fsecurity`);
    await page.getByRole('link', { name: 'Change how you sign in' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/portal/security/signIn`));
    await expect(page.getByTestId('signInSecurity')).toBeVisible();
    await openPortalPage(page, '/portal/security');
    await page.getByLabel('What it is for').fill(name);
    await page.getByRole('button', { name: 'Make the token' }).click();
    await giveFreshProofWithPassword(page);

    const token = await page.getByLabel('The token').inputValue();
    expect(token.length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'Back to security' }).click();
    expect(await page.content()).not.toContain(token);
    await page.getByTestId('personalTokens').getByRole('button', { name: `Revoke ${name}` }).click();
    await expect(page.getByTestId('done')).toHaveText('The token was revoked. It no longer works.');
    await expect(page.getByTestId('personalTokens')).not.toContainText(name);
});

test('signing out everywhere signs this browser out and forgets what the phone kept', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');
    await expect.poll(() => page.evaluate((key) => window.localStorage.getItem(key), KEPT)).not.toBeNull();

    await openPortalPage(page, '/portal/security');
    await page.getByRole('button', { name: 'Sign out everywhere' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Sign out everywhere' }).click();

    await expect(page.getByTestId('publicNavigation')).toBeVisible();
    expect(await page.evaluate((key) => window.localStorage.getItem(key), KEPT)).toBeNull();
    await page.goto('/portal/security');
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();
});
