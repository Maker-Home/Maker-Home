// The second factor given again on the server's own pages, and a change made through the step before it,
// driven as a person does (docs/design.md SEC-21, SEC-59, R127): an admin signed in on the server's pages
// whose role's powers lapsed is sent to the server's step by a client that is not first-party, gives the
// code there and is sent back to that client's return address with its state and the powers live; and a
// person removes their authenticator app through the step before a change. The reference frontend asks
// the second factor again in its own dialog (frontendDialog.spec.js); these are the pages every other
// client uses. The powers are lapsed by the fixture that goes through the same service as `mh dev
// lapse-role-powers`, so nothing waits out the timers.

import { giveSecondFactor, makeAdmin, PASSWORD } from '../admin/adminSession.js';
import { runFixture } from '../helpers/fixtures.js';
import { siblingAddress } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';
import { authenticatorCode } from './authenticatorCodes.js';
import { checkSignInPage, openSignInPage, serverUrl } from './signInPages.js';

test('an admin whose role powers lapsed gives the second factor again on the server\'s step and is sent back to the client', async ({ page, request }) => {
    const admin = await makeAdmin(request, 'securityScreens', 'systemAdmin');
    // The stage's client return page, on another origin than the server's pages, as a client's is.
    const redirectUri = siblingAddress(`/stage/clientReturns/otherClient${Date.now()}`);
    const client = await runFixture(request, 'frontend', 'otherClient', { returnUrl: redirectUri });
    const state = `again${Date.now()}${Math.floor(Math.random() * 1e9)}`;
    await openSignInPage(page, '/signIn');
    const form = page.locator('form[action$="/signIn/password"]');
    await form.getByLabel('Email address').fill(admin.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(serverUrl('/signIn/secondFactor'));
    await giveSecondFactor(page, admin);
    await expect(page).toHaveURL(serverUrl('/signIn/security'));
    expect(await runFixture(request, 'secondFactorPages', 'lapseRolePowers', { address: admin.address })).toBe(1);
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: admin.address })).toBe(false);

    const again = new URL(serverUrl('/signIn/secondFactor/again'));
    again.search = new URLSearchParams({ client: client.client.publicId, redirectUri, state }).toString();
    await page.goto(again.href);
    await checkSignInPage(page, null);
    await giveSecondFactor(page, admin);

    await expect(page).toHaveURL(new RegExp(`^${redirectUri.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\?`));
    await expect(page.getByText('Back at the client.')).toBeVisible();
    expect(new URL(page.url()).searchParams.get('state'), 'the state comes back as it was sent').toBe(state);
    expect(new URL(page.url()).searchParams.get('error')).toBeNull();
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: admin.address })).toBe(true);
});

test('an authenticator app is removed through the step before a change, which names the change', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });
    await openSignInPage(page, '/signIn');
    const form = page.locator('form[action$="/signIn/password"]');
    await form.getByLabel('Email address').fill(made.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await page.getByLabel('Code from your authenticator app').fill(authenticatorCode(made.secret, 1));
    await page.locator('form').filter({ has: page.getByLabel('Code from your authenticator app') }).getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(serverUrl('/signIn/security'));

    await openSignInPage(page, '/signIn/security/secondFactor');
    await page.getByRole('button', { name: 'Remove Sample phone' }).click();
    await expect(page).toHaveURL(serverUrl('/signIn/secondFactor/change'));
    await checkSignInPage(page, null);
    await expect(page.getByTestId('reauthentication-action')).toHaveText('Remove the authenticator app you chose');
    await page.getByRole('link', { name: 'Use a recovery code' }).click();
    await page.getByLabel('Recovery code', { exact: true }).fill(made.recoveryCodes[0]);
    await page.locator('form').filter({ has: page.getByLabel('Recovery code', { exact: true }) }).getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(serverUrl('/signIn/security/secondFactor'));
    await expect(page.getByTestId('authenticator')).toHaveCount(1);
    await page.getByRole('button', { name: 'Remove Sample phone' }).click();

    await expect(page).toHaveURL(serverUrl('/signIn/security/secondFactor'));
    await expect(page.getByTestId('status')).toContainText('It is removed.');
    await expect(page.getByTestId('authenticator')).toHaveCount(0);
});
