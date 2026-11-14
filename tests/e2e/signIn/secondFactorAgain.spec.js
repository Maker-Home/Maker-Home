// The second factor given again, and a change made through the step before it, driven as a person does
// (docs/design.md SEC-21, SEC-59, R127): an admin whose role's powers lapsed opens an admin page, is led
// from the frontend to the server's step, gives the code there and lands back on that page with the
// powers live, the form's post held to the content security policy through the redirect to the client;
// and a person removes their authenticator app through the step before a change. The powers are lapsed by
// the fixture that goes through the same service as `mh dev lapse-role-powers`, so nothing waits out the
// timers.

import { giveSecondFactor, openAdminPage, PASSWORD, signInAsAdmin } from '../admin/adminSession.js';
import { runFixture } from '../helpers/fixtures.js';
import { stage } from '../helpers/stage.js';
import { expect, expectErrorStatus, test } from '../helpers/watch.js';
import { authenticatorCode } from './authenticatorCodes.js';
import { checkSignInPage, openSignInPage, serverAddress } from './signInPages.js';

test('an admin whose role powers lapsed gives the second factor again and lands back on the admin page', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request);
    await openAdminPage(page, '/admin/roles');
    expect(await runFixture(request, 'secondFactorPages', 'lapseRolePowers', { address: admin.address })).toBe(1);

    // With the powers lapsed the API refuses the page, and the frontend answers that with its status.
    expectErrorStatus(page, '/admin/roles', 403);
    await page.goto('/admin/roles');
    await page.getByTestId('secondFactorAgain').click();
    await expect(page.getByTestId('giveProof')).toHaveAttribute('data-kind', 'secondFactor');
    await page.getByRole('link', { name: 'Give your second factor' }).click();
    await expect(page).toHaveURL(new RegExp(`^${serverAddress('/signIn/secondFactor/again').replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`));
    await checkSignInPage(page, null);
    await giveSecondFactor(page, admin);

    await expect(page).toHaveURL(`${stage.frontendUrl}/admin/roles`);
    await expect(page.getByTestId('adminNavigation')).toBeVisible();
    await expect(page.getByTestId('refusal')).toHaveCount(0);
    await expect(page.getByTestId('roles').getByRole('row', { name: /System admin/ })).toBeVisible();
    await expect(page.getByTestId('secondFactorAgain')).toHaveCount(0);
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
