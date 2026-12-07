// A person's own sign-in security on the frontend's portal pages, driven as a person does (docs/design.md
// POR-16, SEC-2, SEC-59, MEM-21, R95, D199): the password changed on its own page with the password in use
// and the second factor in the same form, after which the new one signs in and the old one does not; a
// change of the sign-in address refused while the undo of the last one can still be pressed; an
// authenticator app set up through the dialog, its recovery codes shown once and on no later page; an app
// removed through the dialog; and new recovery codes made, shown once, replacing the old ones.

import { fillSecondFactor, answerReauthentication, makeAdmin, signIn } from '../admin/adminSession.js';
import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../helpers/watch.js';
import { answerReauthenticationWithPassword } from '../portal/shell/portalPages.js';
import { authenticatorCode } from './authenticatorCodes.js';
import {
    doneButton, frontendAddress, givePassword, mayBeRefusedInPlace, PASSWORD, signInWithPassword, signOutOfThePortal,
    startsWith,
} from './frontendSignInPages.js';

/** How you sign in, the page that lists a person's second factors and adds and removes them. */
const SECOND_FACTORS = '/portal/security/signIn';

/**
 * The recovery codes shown on the page in hand.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string[]>} The codes, ten of them.
 */
async function shownRecoveryCodes(page) {
    const codes = page.getByTestId('recoveryCodes').getByRole('listitem');
    await expect(codes).toHaveCount(10);
    return (await codes.allInnerTexts()).map((code) => code.trim());
}

test('the password is changed with the password in use and the second factor, and then only the new one signs in', async ({ page, request }) => {
    const admin = await makeAdmin(request, 'securityScreens', 'systemAdmin');
    await signIn(page, admin, '/portal/security/signIn');
    await openPage(page, '/portal/security/signIn');
    await expect(page.getByTestId('signInSecurity')).toBeVisible();
    const newPassword = `a changed password of its own ${Date.now()}`;

    await openPage(page, '/portal/security/password');
    const form = page.getByTestId('passwordForm');
    await form.getByLabel('New password').fill(newPassword);
    await form.getByLabel('Current password').fill(PASSWORD);
    await fillSecondFactor(form, admin);
    await form.getByRole('button', { name: 'Change password' }).click();

    await expect(page).toHaveURL(startsWith(frontendAddress('/portal/security')));
    expect(await page.content(), 'neither password is in the page').not.toContain(newPassword);
    expect(await page.content()).not.toContain(PASSWORD);
    await page.goto('/portal');
    await signOutOfThePortal(page);
    expectErrorStatus(page, '/signIn/password', 422);
    await signInWithPassword(page, admin.address, PASSWORD);
    await expect(page.getByTestId('signInError')).toBeVisible();
    await givePassword(page, admin.address, newPassword);
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn/secondFactor')));
});

test('a change of the sign-in address is refused while the undo of the last one can still be pressed', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withOwnAddressChanged', { password: PASSWORD });
    await signInWithPassword(page, made.address, PASSWORD, '/portal/security/signInAddress');
    await expect(page).toHaveURL(frontendAddress('/portal/security/signInAddress'));

    await openPage(page, '/portal/security/signInAddress');

    // The server refuses a change while the undo runs, so the page says until when and offers no form.
    await expect(page.getByTestId('undoPending')).toContainText('can still be undone');
    await expect(page.getByTestId('undoPending').locator('time')).toBeVisible();
    await expect(page.getByTestId('signInAddressForm')).toHaveCount(0);
    await expect(page.getByLabel('New email address')).toHaveCount(0);
});

test('an authenticator app is set up through the dialog, and its recovery codes are shown once', async ({ page, request }) => {
    const member = await runFixture(request, 'securityScreens', 'member', { password: PASSWORD });
    await signIn(page, member, SECOND_FACTORS);
    await openPage(page, SECOND_FACTORS);

    await page.getByRole('button', { name: 'Add an authenticator app' }).click();
    await answerReauthenticationWithPassword(page);
    await expect(page.getByTestId('authenticatorQr')).toBeVisible();
    const secret = await page.getByTestId('authenticatorSecret').inputValue();
    await page.getByLabel('What to call it, such as the phone it is on').fill('Phone');
    await page.getByLabel('The code your app shows now').fill(authenticatorCode(secret));
    await page.getByRole('button', { name: 'Confirm and set it up' }).click();
    const codes = await shownRecoveryCodes(page);
    await doneButton(page).click();

    await openPage(page, SECOND_FACTORS);
    await expect(page.getByTestId('secondFactors')).toContainText('Phone');
    await expect(page.getByTestId('recoveryCodes')).toHaveCount(0);
    const content = await page.content();
    expect(content, 'the app\'s secret is on no later page').not.toContain(secret.replace(/\s+/g, ''));
    for (const code of codes) {
        expect(content, 'no recovery code is on a later page').not.toContain(code);
    }
});

test('an authenticator app is removed through the dialog', async ({ page, request }) => {
    const made = await runFixture(request, 'secondFactorPages', 'withAuthenticator', { password: PASSWORD });
    await signInWithPassword(page, made.address, PASSWORD, SECOND_FACTORS);
    const step = page.getByRole('region', { name: 'With a code from your authenticator app' });
    await step.getByLabel('The code your app shows now').fill(authenticatorCode(made.secret, 1));
    await step.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(frontendAddress(SECOND_FACTORS));
    await openPage(page, SECOND_FACTORS);
    const factors = page.getByTestId('secondFactors');
    await expect(factors).toContainText('Sample phone');

    await factors.getByRole('button', { name: /^Remove/ }).first().click();
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();
    const recovery = dialog.getByRole('region', { name: 'With a recovery code' });
    await recovery.getByLabel('Recovery code', { exact: true }).fill(made.recoveryCodes[0]);
    await recovery.getByRole('button', { name: 'Confirm' }).click();
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);

    await openPage(page, SECOND_FACTORS);
    await expect(page.getByTestId('secondFactors')).not.toContainText('Sample phone');
});

test('new recovery codes are made through the dialog and shown once, and the old ones no longer work', async ({ page, request }) => {
    // A long flow: more pages than ten seconds hold on the stage.
    test.setTimeout(30_000);
    const admin = await makeAdmin(request, 'securityScreens', 'systemAdmin');
    await signIn(page, admin, SECOND_FACTORS);
    await openPage(page, SECOND_FACTORS);

    await page.getByRole('button', { name: 'Generate new recovery codes' }).click();
    await answerReauthentication(page, admin);
    const codes = await shownRecoveryCodes(page);
    expect(codes, 'the codes are new').not.toContain(admin.recoveryCodes[0]);

    await openPage(page, SECOND_FACTORS);
    await expect(page.getByTestId('recoveryCodes')).toHaveCount(0);
    expect(await page.content()).not.toContain(codes[0]);
    await page.goto('/portal');
    await signOutOfThePortal(page);
    await signInWithPassword(page, admin.address, PASSWORD);
    const step = page.getByRole('region', { name: 'With a recovery code' });
    await mayBeRefusedInPlace(page, step, 422);
    await step.getByLabel('Recovery code', { exact: true }).fill(admin.recoveryCodes[admin.recoveryCodes.length - 1]);
    await step.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn/secondFactor')));
    await step.getByLabel('Recovery code', { exact: true }).fill(codes[0]);
    await step.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(frontendAddress('/portal'));
});
