// Confirming it is you, in the one dialog the frontend draws over the page the action was pressed on,
// driven as a person does (docs/design.md SEC-21, SEC-59, R91, R127, D200): one dialog that says in the
// server's words what is about to be done, one answer, and the action done, its row read back; a wrong
// code drawn back in the dialog with the form still kept, then the right one; an admin whose role's powers
// lapsed pressing an action that also asks a reauthentication, asked once, one answer doing both; a form sent while
// the powers are lapsed, sent once the second factor is given again; a page read while they are lapsed,
// opened again once it is given; a member with no second factor, with the password; and a person with no
// password, by an emailed link that lands on the frontend, works in the browser that asked and in no
// other; a reload draws the dialog again while the form waits; Cancel drops the kept form; and a browser whose sign-in the server no longer knows is signed in
// again and offered the kept form at /confirm/again. The browser never leaves the frontend. The powers are lapsed by the fixture that goes through the
// same service as `mh dev lapse-role-powers`, so nothing waits out the timers.

import {
    fillSecondFactor, answerReauthentication, giveSecondFactor, makeAdmin, openAdminPage, PASSWORD, signIn, signInAsAdmin,
} from '../admin/adminSession.js';
import { checkAccessibility } from '../helpers/accessibility.js';
import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { BROWSER_COOKIE } from '../helpers/smoke.js';
import { expect, expectErrorStatus, test } from '../helpers/watch.js';
import { answerReauthenticationWithPassword } from '../portal/shell/portalPages.js';
import { authenticatorCode } from './authenticatorCodes.js';
import { frontendAddress, serverVisits, startsWith } from './frontendSignInPages.js';

/** What the dialog says making a personal token is, in the server's words. */
const MAKE_A_TOKEN = 'Make a personal token';

/**
 * Ask for a personal token on the portal's Security page, which asks a reauthentication each time.
 *
 * @param {import('@playwright/test').Page} page The page, on the Security page.
 * @param {string} name What the token is for.
 */
async function askForAToken(page, name) {
    await page.getByTestId('makeTokenForm').getByLabel('Name', { exact: true }).fill(name);
    await page.getByRole('button', { name: 'Create the token' }).click();
}

/**
 * Assert the token is shown once on the page the action landed on, and that the Security page lists it,
 * as the API read it back.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} name What the token is for.
 * @param {string} listedAt The page that lists the person's tokens.
 */
async function expectTheToken(page, name, listedAt) {
    await expect(page.getByLabel('The token')).toHaveValue(/.{21,}/);
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await openPage(page, listedAt);
    await expect(page.getByTestId('personalTokens')).toContainText(name);
}

test('one dialog, one answer, and the action is done', async ({ page, context, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/portal/security' });
    const visits = serverVisits(context);
    const name = `Dialog script ${Date.now()}`;

    await askForAToken(page, name);

    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('reauthentication-action')).toContainText(MAKE_A_TOKEN);
    await expect(dialog.getByRole('link', { name: 'Cancel' })).toBeVisible();
    await checkAccessibility(page);
    await giveSecondFactor(page, admin);

    await expectTheToken(page, name, '/portal/security');
    expect(visits, 'the browser never went to the server').toEqual([]);
});

test('a wrong code is drawn back in the dialog with the form still kept, and the right one then sends it', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/portal/security' });
    const name = `Retried script ${Date.now()}`;
    await askForAToken(page, name);
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();

    // A code of a time step far from now, which the server never accepts.
    const region = dialog.getByRole('region', { name: 'With a code from your authenticator app' });
    await region.getByLabel('The code your app shows now').fill(authenticatorCode(admin.authenticatorSecret, 20));
    await region.getByRole('button', { name: 'Confirm' }).click();

    await expect(page.getByTestId('confirmDialog').getByTestId('confirmError')).toBeVisible();
    await expect(page.getByTestId('confirmDialog').getByTestId('reauthentication-action')).toContainText(MAKE_A_TOKEN);
    await expect(page.getByTestId('confirmDialog').getByLabel('The code your app shows now')).toHaveValue('');
    await answerReauthentication(page, admin);

    await expectTheToken(page, name, '/portal/security');
});

test('with the role\'s powers lapsed, an action that also asks a reauthentication is asked once and one answer does both', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/portal/security' });
    const name = `Lapsed script ${Date.now()}`;
    expect(await runFixture(request, 'secondFactorPages', 'lapseRolePowers', { address: admin.address })).toBe(1);

    await askForAToken(page, name);
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await giveSecondFactor(page, admin);

    await expect(page.getByLabel('The token')).toHaveValue(/.{21,}/);
    await expect(page.getByTestId('confirmDialog'), 'nothing more is asked').toHaveCount(0);
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: admin.address })).toBe(true);
    await expectTheToken(page, name, '/portal/security');
});

test('a form sent while the role\'s powers are lapsed is sent once the second factor is given again', async ({ page, request }) => {
    // A long flow: more pages than ten seconds hold on the stage.
    test.setTimeout(30_000);
    const admin = await signInAsAdmin(page, request, { path: '/admin/keys' });
    const key = await runFixture(request, 'securityScreens', 'integrationKey');
    // The key's own page, whose form is sent in place.
    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    expect(await runFixture(request, 'secondFactorPages', 'lapseRolePowers', { address: admin.address })).toBe(1);

    await page.getByLabel('Warn if not used for (seconds)').fill('900');
    // The key's page the dialog is drawn over is itself refused while the powers are lapsed, and answers
    // with that status.
    expectErrorStatus(page, `/admin/keys/${key.publicId}`, 403);
    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await giveSecondFactor(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Key saved');
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await openAdminPage(page, `/admin/keys/${key.publicId}`);
    await expect(page.getByLabel('Warn if not used for (seconds)')).toHaveValue('900');
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: admin.address })).toBe(true);
});

test('a page read while the role\'s powers are lapsed opens again once the second factor is given', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request);
    await openAdminPage(page, '/admin/roles');
    expect(await runFixture(request, 'secondFactorPages', 'lapseRolePowers', { address: admin.address })).toBe(1);

    // With the powers lapsed the API refuses the page, and the frontend answers with that status.
    expectErrorStatus(page, '/admin/roles', 403);
    await page.goto('/admin/roles');
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await giveSecondFactor(page, admin);

    await expect(page).toHaveURL(frontendAddress('/admin/roles'));
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await expect(page.getByTestId('refusal')).toHaveCount(0);
    await expect(page.getByTestId('roles').getByRole('row', { name: /System admin/ })).toBeVisible();
    expect(await runFixture(request, 'secondFactorPages', 'rolePowersLive', { address: admin.address })).toBe(true);
});

test('a member with no second factor confirms with the password', async ({ page, request }) => {
    const member = await runFixture(request, 'portalGroundScreens', 'member', { password: PASSWORD });
    await signIn(page, member, '/portal/security');
    const name = `Member script ${Date.now()}`;

    await askForAToken(page, name);
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('reauthentication-action')).toContainText(MAKE_A_TOKEN);
    await expect(dialog.getByRole('region', { name: 'With a code from your authenticator app' })).toHaveCount(0);
    await answerReauthenticationWithPassword(page);

    await expectTheToken(page, name, '/portal/security');
});

test('a person with no password confirms by an emailed link, which works in the browser that asked and in no other', async ({ page, request, newContext }) => {
    const made = await runFixture(request, 'signInPages', 'withoutPassword');
    await page.goto('/portal/security');
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn')));
    await page.goto(await runFixture(request, 'signInPages', 'link', { address: made.address, type: 'signIn', onFrontend: true }));
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(startsWith(frontendAddress('/')));
    await openPage(page, '/portal/security');
    const name = `Linked script ${Date.now()}`;

    await askForAToken(page, name);
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('region', { name: 'With your password' })).toHaveCount(0);
    await dialog.getByRole('button', { name: 'Email me a link' }).click();
    await expect(page.getByTestId('refusal')).toHaveCount(0);
    // The fixture's link, for the reauthentication the dialog asked, stands for the one the message carries.
    const link = await runFixture(request, 'signInPages', 'reauthenticationLink', { address: made.address });
    expect(link).toMatch(/^\/confirm\/link\?secret=/);

    const elsewhere = await (await newContext()).newPage();
    // Opened where nobody is signed in, the landing says so and answers with its status.
    expectErrorStatus(elsewhere, '/confirm/linkOpened', 409);
    await elsewhere.goto(link);
    await expect(elsewhere.getByTestId('confirmLinkElsewhere')).toBeVisible();
    await expect(elsewhere.getByRole('button', { name: 'Confirm' })).toHaveCount(0);

    await page.goto(link);
    await expect(page).toHaveURL(frontendAddress('/confirm/linkOpened'));
    expect(page.url(), 'no secret is left in the address').not.toContain('secret');
    await expect(page.getByTestId('reauthentication-action')).toContainText(MAKE_A_TOKEN);
    await checkAccessibility(page);
    await page.getByRole('button', { name: 'Confirm' }).click();

    await expectTheToken(page, name, '/portal/security');
});

test('a reload draws the dialog again while the form waits, and its Cancel still drops the form', async ({ page, request }) => {
    const admin = await makeAdmin(request, 'securityScreens', 'systemAdmin');
    await signIn(page, admin, '/portal/security');
    const name = `Reloaded script ${Date.now()}`;

    await askForAToken(page, name);
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await page.reload();

    await expect(page.getByTestId('confirmDialog').getByTestId('reauthentication-action')).toContainText(MAKE_A_TOKEN);
    await page.getByTestId('confirmDialog').getByRole('link', { name: 'Cancel' }).click();
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await page.reload();
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
});

test('Cancel drops the kept form, and the action pressed again is asked anew', async ({ page, request }) => {
    const admin = await makeAdmin(request, 'securityScreens', 'systemAdmin');
    await signIn(page, admin, '/portal/security');
    const name = `Cancelled script ${Date.now()}`;

    await askForAToken(page, name);
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await page.getByTestId('confirmDialog').getByRole('link', { name: 'Cancel' }).click();

    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await expect(page).toHaveURL(startsWith(frontendAddress('/portal/security')));
    await expect(page.getByTestId('personalTokens')).not.toContainText(name);
    await askForAToken(page, name);
    const region = await fillSecondFactor(page.getByTestId('confirmDialog'), admin);
    await region.getByRole('button', { name: 'Confirm' }).click();
    await expectTheToken(page, name, '/portal/security');
});

test('a browser whose sign-in the server no longer knows signs in again, and the kept form is offered again', async ({ page, context, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/portal/security' });
    const name = `Kept script ${Date.now()}`;
    // As a browser signed in before its handle was kept: the token still works, and the handle names nothing.
    await context.clearCookies({ name: BROWSER_COOKIE });

    await askForAToken(page, name);

    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn')));
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(admin.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn/secondFactor')));
    await giveSecondFactor(page, admin);

    // Signed in again, the browser comes back by /confirm/again to the page the form was sent from, with
    // the dialog asked anew over it; its one answer sends the form as it was typed.
    await expect(page).toHaveURL(startsWith(frontendAddress('/portal/security')));
    await expect(page.getByTestId('confirmDialog').getByTestId('reauthentication-action')).toContainText(MAKE_A_TOKEN);
    await answerReauthentication(page, admin);
    await expectTheToken(page, name, '/portal/security');
});
