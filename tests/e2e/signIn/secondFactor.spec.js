// The second factor on the server's sign-in pages, driven as a person does (docs/design.md SEC-2, SEC-21,
// SEC-59, API-13, OPS-31, D117): signing in with a code from an authenticator app, with a recovery code,
// and with a passkey on the browser's virtual authenticator; setting up an authenticator app from its QR
// code's secret; and a system admin's set-up link through a password and a second factor to live role
// powers. Every page passes the sign-in pages' checks (signInPages.js), the passkey's one script among
// them, and nothing reaches the console.

import { runFixture } from '../helpers/fixtures.js';
import { expect, test } from '../helpers/watch.js';
import { authenticatorCode } from './authenticatorCodes.js';
import { checkSignInPage, openSignInPage, serverAddress } from './signInPages.js';

/** A password long enough for any account. */
const PASSWORD = 'a sample password long enough';

/**
 * Give the password on the sign-in page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} address The address typed.
 */
async function givePassword(page, address) {
    await openSignInPage(page, '/signIn');
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
}

/**
 * Give the browser a virtual authenticator that answers as a passkey would, with the person present and
 * verified.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').BrowserContext} context Its context.
 */
async function addVirtualAuthenticator(page, context) {
    const devtools = await context.newCDPSession(page);
    await devtools.send('WebAuthn.enable');
    await devtools.send('WebAuthn.addVirtualAuthenticator', {
        options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true },
    });
}

test('a password alone does not sign in a person with an app, and a code from it does', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });

    await givePassword(page, made.address);
    await expect(page).toHaveURL(serverAddress('/signIn/secondFactor'));
    await checkSignInPage(page, null);
    await page.goto(serverAddress('/signIn/security'));
    await expect(page).toHaveURL(serverAddress('/signIn'));

    await givePassword(page, made.address);
    await page.getByLabel('The code your app shows now').fill(authenticatorCode(made.secret, 1));
    await page.getByRole('region', { name: 'With a code from your authenticator app' }).getByRole('button', { name: 'Go on' }).click();

    await expect(page).toHaveURL(serverAddress('/signIn/security'));
    await expect(page.getByTestId('signed-in-as')).toBeVisible();
});

test('a recovery code signs in once', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });
    const useRecoveryCode = async () => {
        await givePassword(page, made.address);
        await page.getByLabel('Recovery code', { exact: true }).fill(made.recoveryCodes[0]);
        await page.getByRole('region', { name: 'With a recovery code' }).getByRole('button', { name: 'Go on' }).click();
    };

    await useRecoveryCode();
    await expect(page).toHaveURL(serverAddress('/signIn/security'));
    await page.getByRole('link', { name: 'Sign out' }).click();
    await page.getByRole('button', { name: 'Sign out' }).click();

    await useRecoveryCode();
    await expect(page).toHaveURL(serverAddress('/signIn/secondFactor'));
    await expect(page.getByTestId('errors')).toContainText('That recovery code is not right, or was used already.');
});

test('an authenticator app is set up from its secret and counts once its first code is confirmed', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    await givePassword(page, made.address);
    await expect(page).toHaveURL(serverAddress('/signIn/security'));

    await page.getByRole('link', { name: /Set up or remove an authenticator app/ }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor'));
    await checkSignInPage(page, null);
    await page.getByLabel('Your password now').first().fill(PASSWORD);
    await page.getByRole('button', { name: 'Set up an authenticator app' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor/authenticator'));
    await checkSignInPage(page, null);
    await expect(page.getByRole('img', { name: 'A QR code for your authenticator app to scan' })).toBeVisible();
    await expect(page.getByTestId('qr-code').locator('rect')).toHaveAttribute('fill', 'white');
    await expect(page.getByTestId('qr-code').locator('path')).toHaveAttribute('fill', 'black');
    const secret = await page.getByTestId('secret').innerText();

    await page.getByLabel('What to call it, such as the phone it is on').fill('Phone');
    await page.getByLabel('The code your app shows now').fill(authenticatorCode(secret));
    await page.getByRole('button', { name: 'Confirm and set it up' }).click();

    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor/recoveryCodes'));
    await expect(page.getByTestId('recovery-codes').getByRole('listitem')).toHaveCount(10);
    await page.getByRole('link', { name: 'Done' }).click();
    await expect(page.getByTestId('authenticator')).toContainText('Phone');
    await page.goto(serverAddress('/signIn/security/secondFactor/authenticator'));
    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor'));
    await expect(page.getByText(secret)).toHaveCount(0);
});

test('a passkey registered on the virtual authenticator signs in as the second factor', async ({ page, context, request }) => {
    await addVirtualAuthenticator(page, context);
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    await givePassword(page, made.address);
    await openSignInPage(page, '/signIn/security/secondFactor');
    await page.getByLabel('Your password now').nth(1).fill(PASSWORD);
    await page.getByRole('button', { name: 'Register a passkey or security key' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor/passkey'));
    await checkSignInPage(page, null);
    await page.getByLabel('What to call it, such as the device or key').fill('This browser');
    await page.getByRole('button', { name: 'Register it' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor/recoveryCodes'));
    await page.getByRole('link', { name: 'Done' }).click();
    await expect(page.getByTestId('passkey')).toContainText('This browser');
    await page.goto(serverAddress('/signIn/signOut'));
    await page.getByRole('button', { name: 'Sign out' }).click();

    await givePassword(page, made.address);
    await expect(page).toHaveURL(serverAddress('/signIn/secondFactor'));
    await page.getByRole('button', { name: 'Use your passkey or security key' }).click();

    await expect(page).toHaveURL(serverAddress('/signIn/security'));
    await expect(page.getByTestId('signed-in-as')).toBeVisible();
});

test('a system admin\'s set-up link leads through a password and a second factor to live role powers', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'systemAdminWithSetUpLink');

    await page.goto(serverAddress(made.link));
    await page.getByLabel('New password').fill(PASSWORD);
    await page.getByLabel('The same password again').fill(PASSWORD);
    await page.getByRole('button', { name: 'Save the password and sign in' }).click();

    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor'));
    await expect(page.getByTestId('role-needs-second-factor')).toBeVisible();
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: made.address })).toBe(false);
    await page.getByLabel('Your password now').first().fill(PASSWORD);
    await page.getByRole('button', { name: 'Set up an authenticator app' }).click();
    const secret = await page.getByTestId('secret').innerText();
    await page.getByLabel('What to call it, such as the phone it is on').fill('Phone');
    await page.getByLabel('The code your app shows now').fill(authenticatorCode(secret));
    await page.getByRole('button', { name: 'Confirm and set it up' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security/secondFactor/recoveryCodes'));

    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: made.address })).toBe(true);
    await page.getByRole('link', { name: 'Done' }).click();
    await expect(page.getByTestId('role-needs-second-factor')).toHaveCount(0);
});
