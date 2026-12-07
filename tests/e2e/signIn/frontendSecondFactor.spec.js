// The second factor on the frontend, driven as a person does (docs/design.md SEC-2, SEC-21, SEC-59,
// API-13, D199): a password alone does not sign in a person with an app and a code from it does; a
// recovery code signs in once; a wrong code is refused and drawn back empty, and the right one then goes
// through; a role holder with no second factor is led from the password to setting one up, sees the
// recovery codes once, and goes on to the page asked for with the role's powers live; and a passkey made
// on the frontend with the browser's virtual authenticator signs in there, while the server's own pages
// say it belongs to another address and offer a recovery code.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { answerReauthenticationWithPassword } from '../portal/shell/portalPages.js';
import { authenticatorCode } from './authenticatorCodes.js';
import {
    addVirtualAuthenticator, doneButton, frontendAddress, givePassword, mayBeRefusedInPlace, PASSWORD, runThePasskeyCall,
    signInWithPassword, signOutOfThePortal, startsWith,
} from './frontendSignInPages.js';
import { checkSignInPage, openSignInPage, serverAddress } from './signInPages.js';

/** The region of the step for a code from an app. */
const WITH_CODE = 'With a code from your authenticator app';

/** The region of the step for a recovery code. */
const WITH_RECOVERY_CODE = 'With a recovery code';

/**
 * Assert that the browser is on the frontend's step after the password, and that the step passes the
 * checks every page owes.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectTheStep(page) {
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn/secondFactor')));
    await expect(page.getByTestId('secondFactorStep')).toBeVisible();
}

/**
 * Type a recovery code at the step and press Continue.
 *
 * @param {import('@playwright/test').Page} page The page, on the step.
 * @param {string} code The code.
 */
async function giveRecoveryCode(page, code) {
    const region = page.getByRole('region', { name: WITH_RECOVERY_CODE });
    await region.getByLabel('Recovery code', { exact: true }).fill(code);
    await region.getByRole('button', { name: 'Continue' }).click();
}

/**
 * Type a code of an app at the step and press Continue.
 *
 * @param {import('@playwright/test').Page} page The page, on the step.
 * @param {string} code The code.
 */
async function giveCode(page, code) {
    const region = page.getByRole('region', { name: WITH_CODE });
    await region.getByLabel('The code your app shows now').fill(code);
    await region.getByRole('button', { name: 'Continue' }).click();
}

test('a password alone does not sign in a person with an app, and a code from it does', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });

    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await openPage(page, new URL(page.url()).pathname + new URL(page.url()).search);
    await page.goto('/portal');
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn')));
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();

    await givePassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await giveCode(page, authenticatorCode(made.secret, 1));

    await expect(page).toHaveURL(frontendAddress('/portal'));
    await expect(page.getByTestId('portalNavigation')).toBeVisible();
});

test('a recovery code signs in once, and used again it is refused and not drawn back', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });
    const code = made.recoveryCodes[0];

    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await giveRecoveryCode(page, code);
    await expect(page).toHaveURL(frontendAddress('/portal'));
    await signOutOfThePortal(page);

    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await mayBeRefusedInPlace(page, page.getByRole('region', { name: WITH_RECOVERY_CODE }), 422);
    await giveRecoveryCode(page, code);
    await expectTheStep(page);
    await expect(page.getByRole('region', { name: WITH_RECOVERY_CODE }).getByLabel('Recovery code', { exact: true })).toHaveValue('');
    expect(await page.content(), 'the code typed is nowhere in the page').not.toContain(code);
    await page.goto('/portal');
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn')));
});

test('a wrong code is refused and drawn back empty, and the right one then signs in', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });
    // A code of a time step far from now, which the server never accepts.
    const wrong = authenticatorCode(made.secret, 20);

    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await mayBeRefusedInPlace(page, page.getByRole('region', { name: WITH_CODE }), 422);
    await giveCode(page, wrong);
    await expectTheStep(page);
    await expect(page.getByRole('region', { name: WITH_CODE }).getByLabel('The code your app shows now')).toHaveValue('');

    await giveCode(page, authenticatorCode(made.secret, 1));
    await expect(page).toHaveURL(frontendAddress('/portal'));
});

test('a role holder with no second factor is led to set one up, sees the codes once, and goes on with the role\'s powers live', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'systemAdminWithoutSecondFactor', { password: PASSWORD });

    await signInWithPassword(page, made.address, PASSWORD, '/admin');
    await expect(page).toHaveURL(frontendAddress('/portal/security/signIn'));
    await expect(page.getByTestId('secondFactors')).toBeVisible();
    await expect(page.getByTestId('setUpDue')).toBeVisible();
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: made.address })).toBe(false);

    await page.getByRole('button', { name: 'Add an authenticator app' }).click();
    await answerReauthenticationWithPassword(page);
    await expect(page.getByTestId('authenticatorQr')).toBeVisible();
    const secret = await page.getByTestId('authenticatorSecret').inputValue();
    await page.getByLabel('What to call it, such as the phone it is on').fill('Phone');
    await page.getByLabel('The code your app shows now').fill(authenticatorCode(secret));
    await page.getByRole('button', { name: 'Confirm and set it up' }).click();

    await expect(page.getByTestId('recoveryCodes').getByRole('listitem')).toHaveCount(10);
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: made.address })).toBe(true);
    await doneButton(page).click();
    await expect(page).toHaveURL(frontendAddress('/admin'));
    await expect(page.getByTestId('adminNavigation')).toBeVisible();
    expect(await page.content(), 'the app\'s secret is shown once').not.toContain(secret);
});

test('a passkey made on the frontend signs in there, and the server\'s own pages say it belongs to another address', async ({ page, context, request }) => {
    // A long flow: more pages than ten seconds hold on the stage.
    test.setTimeout(30_000);
    await addVirtualAuthenticator(page, context);
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    await signInWithPassword(page, made.address, PASSWORD, '/portal/security/signIn');
    await expect(page).toHaveURL(frontendAddress('/portal/security/signIn'));
    await openPage(page, '/portal/security/signIn');

    // Two presses: the button on How you sign in, then Create passkey on the one step that names it.
    await page.getByRole('button', { name: 'Add a passkey or security key' }).click();
    await answerReauthenticationWithPassword(page);
    const name = page.getByLabel('Name', { exact: true });
    await expect(name).not.toHaveValue('');
    await name.fill('This browser');
    // The browser's passkey call runs in the page's own script once the options are drawn, and its answer
    // is sent with the name; a passkey is a first factor here, so its recovery codes come with it.
    await runThePasskeyCall(page);
    await expect(page.getByTestId('recoveryCodes').getByRole('listitem')).toHaveCount(10);
    const recoveryCodes = await page.getByTestId('recoveryCodes').getByRole('listitem').allInnerTexts();
    await doneButton(page).click();
    await expect(page).toHaveURL(frontendAddress('/portal/security/signIn'));
    await expect(page.getByTestId('secondFactors')).toContainText('This browser');
    await expect(page.getByTestId('passkeysNotHere')).toHaveCount(0);

    await page.goto('/portal');
    await signOutOfThePortal(page);
    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await page.getByRole('region', { name: 'With your passkey or security key' }).getByRole('button', { name: 'Use your passkey' }).click();
    await expect(page).toHaveURL(frontendAddress('/portal'));

    await openSignInPage(page, '/signIn');
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(made.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/secondFactor'));
    await checkSignInPage(page, null);
    await expect(page.getByTestId('passkeyElsewhere')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Use your passkey or security key' })).toHaveCount(0);
    const recovery = page.getByRole('region', { name: WITH_RECOVERY_CODE });
    await recovery.getByLabel('Recovery code', { exact: true }).fill(recoveryCodes[0].trim());
    await recovery.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security'));
});
