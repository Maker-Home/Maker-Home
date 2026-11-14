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
import { expect, test } from '../helpers/watch.js';
import { authenticatorCode } from './authenticatorCodes.js';
import { checkSignInPage, openSignInPage, serverAddress } from './signInPages.js';

test('an admin whose role powers lapsed gives the second factor again on the server\'s step and is sent back to the client', async ({ page, request }) => {
    const admin = await makeAdmin(request, 'securityScreens', 'systemAdmin');
    const returnAddress = serverAddress(`/otherClient${Date.now()}/again`);
    const client = await runFixture(request, 'frontend', 'otherClient', { returnAddress });
    const state = `again${Date.now()}${Math.floor(Math.random() * 1e9)}`;
    await page.route((url) => url.href.startsWith(`${returnAddress}?`), (route) => route.fulfill({
        status: 200,
        contentType: 'text/html; charset=utf-8',
        body: '<!doctype html><html lang="en"><title>Back at the client</title><p>Back.</p></html>',
    }));
    await openSignInPage(page, '/signIn');
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(admin.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/secondFactor'));
    await giveSecondFactor(page, admin);
    await expect(page).toHaveURL(serverAddress('/signIn/security'));
    expect(await runFixture(request, 'secondFactorPages', 'lapseRolePowers', { address: admin.address })).toBe(1);
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: admin.address })).toBe(false);

    const again = new URL(serverAddress('/signIn/secondFactor/again'));
    again.search = new URLSearchParams({ client: client.client.publicId, returnAddress, state }).toString();
    await page.goto(again.href);
    await checkSignInPage(page, null);
    await giveSecondFactor(page, admin);

    await expect(page).toHaveURL(new RegExp(`^${returnAddress.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\?`));
    expect(new URL(page.url()).searchParams.get('state'), 'the state comes back as it was sent').toBe(state);
    expect(new URL(page.url()).searchParams.get('error')).toBeNull();
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: admin.address })).toBe(true);
});

test('an authenticator app is removed through the step before a change, which names the change', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });
    await openSignInPage(page, '/signIn');
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(made.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await page.getByLabel('The code your app shows now').fill(authenticatorCode(made.secret, 1));
    await page.getByRole('region', { name: 'With a code from your authenticator app' }).getByRole('button', { name: 'Go on' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security'));

    await openSignInPage(page, '/signIn/security/secondFactor');
    await page.getByRole('button', { name: 'Remove Sample phone' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/secondFactor/change'));
    await checkSignInPage(page, null);
    await expect(page.getByTestId('proof-action')).toHaveText('Remove the authenticator app you chose');
    await page.getByLabel('Recovery code', { exact: true }).fill(made.recoveryCodes[0]);
    await page.getByRole('region', { name: 'With a recovery code' }).getByRole('button', { name: 'Go on' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor'));
    await expect(page.getByTestId('authenticator')).toHaveCount(1);
    await page.getByRole('button', { name: 'Remove Sample phone' }).click();

    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor'));
    await expect(page.getByTestId('status')).toContainText('It is removed.');
    await expect(page.getByTestId('authenticator')).toHaveCount(0);
});
