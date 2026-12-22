// The second factor on the frontend, driven as a person does (docs/design.md SEC-2, SEC-21, SEC-59,
// API-13, D199): a password alone does not sign in a person with an app and a code from it does; a
// recovery code signs in once; a wrong code is refused and drawn back empty, and the right one then goes
// through; a role holder with no second factor is led from the password to setting one up, sees the
// recovery codes once, and goes on to the page asked for with the role's powers live; and a passkey made
// on the frontend with the browser's virtual authenticator signs in there alone as the sign-in page loads
// (SEC-70), while the server's own pages say it belongs to another address and offer a recovery code.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { answerReauthenticationWithPassword } from '../portal/shell/portalPages.js';
import { authenticatorCode } from './authenticatorCodes.js';
import {
    addVirtualAuthenticator, doneButton, frontendUrl, givePassword, mayBeRefusedInPlace, PASSWORD, runThePasskeyCall,
    signInWithPassword, signOutOfThePortal, startsWith,
} from './frontendSignInPages.js';
import { checkSignInPage, openSignInPage, serverUrl } from './signInPages.js';

/**
 * The step's form for a code from an app.
 *
 * @param {import('@playwright/test').Page} page The page, on the step.
 * @returns {import('@playwright/test').Locator}
 */
const codeForm = (page) => page.getByTestId('codeForm');

/**
 * The step's form for a recovery code, opened in place by Use a recovery code where the code's form stands.
 *
 * @param {import('@playwright/test').Page} page The page, on the step.
 * @returns {Promise<import('@playwright/test').Locator>}
 */
async function recoveryCodeForm(page) {
    if ((await page.getByTestId('recoveryCodeForm').count()) === 0) {
        await page.getByTestId('useRecoveryCode').click();
    }
    return page.getByTestId('recoveryCodeForm');
}

/**
 * Assert that the browser is on the frontend's step after the password, and that the step passes the
 * checks every page owes.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectTheStep(page) {
    await expect(page).toHaveURL(startsWith(frontendUrl('/sign-in/second-factor')));
    await expect(page.getByTestId('secondFactorStep')).toBeVisible();
}

/**
 * Type a recovery code at the step and press Continue.
 *
 * @param {import('@playwright/test').Page} page The page, on the step.
 * @param {string} code The code.
 */
async function giveRecoveryCode(page, code) {
    const form = await recoveryCodeForm(page);
    await form.getByLabel('Recovery code', { exact: true }).fill(code);
    await form.getByRole('button', { name: 'Continue' }).click();
}

/**
 * Type a code of an app at the step and press Continue.
 *
 * @param {import('@playwright/test').Page} page The page, on the step.
 * @param {string} code The code.
 */
async function giveCode(page, code) {
    const form = codeForm(page);
    await form.getByLabel('Code from your authenticator app').fill(code);
    await form.getByRole('button', { name: 'Continue' }).click();
}

test('a password alone does not sign in a person with an app, and a code from it does', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });

    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await openPage(page, new URL(page.url()).pathname + new URL(page.url()).search);
    await page.goto('/portal');
    await expect(page).toHaveURL(startsWith(frontendUrl('/sign-in')));
    await expect(page.locator('form[action$="/sign-in/password"]')).toBeVisible();

    await givePassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await giveCode(page, authenticatorCode(made.secret, 1));

    await expect(page).toHaveURL(frontendUrl('/portal'));
    await expect(page.getByTestId('portalNavigation')).toBeVisible();
});

test('a recovery code signs in once, and used again it is refused and not drawn back', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });
    const code = made.recoveryCodes[0];

    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await giveRecoveryCode(page, code);
    await expect(page).toHaveURL(frontendUrl('/portal'));
    await signOutOfThePortal(page);

    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await mayBeRefusedInPlace(page, await recoveryCodeForm(page), 422);
    await giveRecoveryCode(page, code);
    await expectTheStep(page);
    await expect(page.getByTestId('recoveryCodeForm').getByLabel('Recovery code', { exact: true })).toHaveValue('');
    expect(await page.content(), 'the code typed is nowhere in the page').not.toContain(code);
    await page.goto('/portal');
    await expect(page).toHaveURL(startsWith(frontendUrl('/sign-in')));
});

test('a wrong code is refused and drawn back empty, and the right one then signs in', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });
    // A code of a time step far from now, which the server never accepts.
    const wrong = authenticatorCode(made.secret, 20);

    await signInWithPassword(page, made.address, PASSWORD);
    await expectTheStep(page);
    await mayBeRefusedInPlace(page, codeForm(page), 422);
    await giveCode(page, wrong);
    await expectTheStep(page);
    await expect(codeForm(page).getByLabel('Code from your authenticator app')).toHaveValue('');

    await giveCode(page, authenticatorCode(made.secret, 1));
    await expect(page).toHaveURL(frontendUrl('/portal'));
});

test('a role holder with no second factor is led to set one up, sees the codes once, and goes on with the role\'s powers live', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'systemAdminWithoutSecondFactor', { password: PASSWORD });

    await signInWithPassword(page, made.address, PASSWORD, '/admin');
    await expect(page).toHaveURL(frontendUrl('/portal/security/sign-in'));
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

    const shown = page.getByTestId('recoveryCodes').getByRole('listitem');
    await expect(shown).toHaveCount(10);
    const codes = (await shown.allInnerTexts()).map((code) => code.trim());
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: made.address })).toBe(true);
    await doneButton(page).click();
    await expect(page).toHaveURL(frontendUrl('/admin'));
    await expect(page.getByTestId('adminNavigation')).toBeVisible();
    expect(await page.content(), 'the app\'s secret is shown once').not.toContain(secret);

    await openPage(page, '/portal/security/sign-in');
    await expect(page.getByTestId('secondFactors')).toContainText('Phone');
    await expect(page.getByTestId('recoveryCodes')).toHaveCount(0);
    const content = await page.content();
    expect(content, 'the app\'s secret is on no later page').not.toContain(secret.replace(/\s+/g, ''));
    for (const code of codes) {
        expect(content, 'no recovery code is on a later page').not.toContain(code);
    }
});

test('a passkey made on the frontend signs in there, and the server\'s own pages say it belongs to another address', async ({ page, context, request }) => {
    // A long flow: more pages than ten seconds hold on the stage.
    test.setTimeout(30_000);
    await addVirtualAuthenticator(page, context);
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    await signInWithPassword(page, made.address, PASSWORD, '/portal/security/sign-in');
    await expect(page).toHaveURL(frontendUrl('/portal/security/sign-in'));
    await openPage(page, '/portal/security/sign-in');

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
    await expect(page).toHaveURL(frontendUrl('/portal/security/sign-in'));
    await expect(page.getByTestId('secondFactors')).toContainText('This browser');
    await expect(page.getByTestId('passkeysNotHere')).toHaveCount(0);

    await page.goto('/portal');
    await signOutOfThePortal(page);
    const visited = [];
    page.on('framenavigated', (frame) => {
        if (frame === page.mainFrame()) {
            visited.push(new URL(frame.url()).pathname);
        }
    });
    // The sign-in page asks the browser for a passkey as it loads (conditional mediation, SEC-70), and the
    // virtual authenticator answers at once: the passkey signs in alone, with no password and no second step.
    await page.goto('/portal');
    await expect(page).toHaveURL(frontendUrl('/portal'));
    expect(visited, 'the browser went through the sign-in page').toContain('/sign-in');
    expect(visited, 'no second step was asked').not.toContain('/sign-in/second-factor');

    await openSignInPage(page, '/signIn');
    const form = page.locator('form[action$="/signIn/password"]');
    await form.getByLabel('Email address').fill(made.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(serverUrl('/signIn/secondFactor'));
    await checkSignInPage(page, null);
    await expect(page.getByTestId('passkeyElsewhere')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Use your passkey' })).toHaveCount(0);
    const useRecoveryCode = page.getByRole('link', { name: 'Use a recovery code' });
    if (await useRecoveryCode.isVisible()) {
        await useRecoveryCode.click();
    }
    const recovery = page.locator('form').filter({ has: page.getByLabel('Recovery code', { exact: true }) });
    await recovery.getByLabel('Recovery code', { exact: true }).fill(recoveryCodes[0].trim());
    await recovery.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(serverUrl('/signIn/security'));
});
