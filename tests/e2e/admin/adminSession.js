// What every spec of the admin screens shares: signing a person in at the frontend as a person does, from
// an admin page through the server's sign-in pages and back, with the password and, for an admin, the
// second factor (docs/design.md SEC-2, SEC-59: a role's powers are live only in a sign-in session where a
// second factor was proven); and the fresh-proof round trip, from the frontend's page that leads to the
// proof, through the server's step, to the Finish press back on the frontend that sends the kept form, or,
// for a page that only reads, straight back to that page.
//
// Each admin fixture answers the admin's authenticator secret and recovery codes. The server accepts a
// code of the time step now and of the one either side, each once, and the fixture's set-up used the
// code of its own step, so a spec types the next step's code and then the current one, and once both
// are used, a recovery code, each once. Nothing waits for the clock.

import { authenticatorCode } from '../signIn/authenticatorCodes.js';
import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { stage } from '../helpers/stage.js';
import { expect } from '../helpers/watch.js';

/** A password long enough for any account. */
export const PASSWORD = 'a sample password long enough';

/** The length of an authenticator's time step, in milliseconds. */
const STEP_MILLISECONDS = 30_000;

/**
 * What each admin's second factor has given so far, by the app's secret: the time steps whose code the
 * server has accepted, and how many recovery codes are used.
 *
 * @type {Map<string, { steps: Set<number>, recoveryCodesUsed: number }>}
 */
const given = new Map();

/**
 * The time step now.
 *
 * @returns {number} The step.
 */
function stepNow() {
    return Math.floor(Date.now() / STEP_MILLISECONDS);
}

/**
 * An address on the frontend or the server as a pattern for the start of a URL.
 *
 * @param {string} address The address.
 * @returns {RegExp} The pattern.
 */
function startsWith(address) {
    return new RegExp(`^${address.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`);
}

/**
 * A word no other run or spec has used, for names a spec searches for.
 *
 * @param {string} prefix What the word starts with.
 * @returns {string} The word.
 */
export function ownWord(prefix) {
    return `${prefix}${Date.now().toString(36)}${Math.floor(Math.random() * 1e6).toString(36)}`;
}

/**
 * Make an admin through one of the fixtures that answer an authenticator secret and recovery codes, and
 * note the step whose code the set-up used.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @param {string} fixture The fixture: adminScreens, securityScreens, systemScreens, integrationScreens.
 * @param {string} method Its method that makes the admin.
 * @returns {Promise<{ person: { type: string, publicId: string }, address: string, authenticatorSecret: string, recoveryCodes: string[] }>} The admin.
 */
export async function makeAdmin(request, fixture, method) {
    const before = stepNow();
    const admin = await runFixture(request, fixture, method, { password: PASSWORD });
    given.set(admin.authenticatorSecret, { steps: new Set([before, stepNow()]), recoveryCodesUsed: 0 });
    return admin;
}

/**
 * Give the second factor on the server's step page, the one after the password at sign-in or the one a
 * fresh proof leads to: a code of the admin's app the server has not accepted yet, or a recovery code
 * when the app has none left in this time step.
 *
 * @param {import('@playwright/test').Page} page The page, on the server's step page.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who gives it.
 */
export async function giveSecondFactor(page, admin) {
    const state = given.get(admin.authenticatorSecret);
    expect(state, 'the admin was made with makeAdmin()').toBeDefined();
    const now = stepNow();
    const step = [now + 1, now].find((candidate) => !state.steps.has(candidate));
    if (step !== undefined) {
        state.steps.add(step);
        const form = page.getByRole('region', { name: 'With a code from your authenticator app' });
        await form.getByLabel('The code your app shows now').fill(authenticatorCode(admin.authenticatorSecret, step - now));
        await form.getByRole('button', { name: 'Go on' }).click();
        return;
    }
    const code = admin.recoveryCodes[state.recoveryCodesUsed];
    expect(code, 'the admin has a recovery code left').toBeDefined();
    state.recoveryCodesUsed += 1;
    const form = page.getByRole('region', { name: 'With a recovery code' });
    await form.getByLabel('Recovery code', { exact: true }).fill(code);
    await form.getByRole('button', { name: 'Go on' }).click();
}

/**
 * Sign a person in at the frontend: from a page of it that needs a sign-in, through the server's sign-in
 * page and, for a person with an authenticator app, its second factor step, back to that page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ address: string, authenticatorSecret?: string, recoveryCodes?: string[] }} person Who signs in.
 * @param {string} [path] The frontend's page to start from, which the browser comes back to.
 */
export async function signIn(page, person, path = '/admin') {
    await page.goto(path);
    await expect(page).toHaveURL(startsWith(`${stage.serverUrl}/signIn`));
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(person.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    if (person.authenticatorSecret !== undefined) {
        await expect(page).toHaveURL(`${stage.serverUrl}/signIn/secondFactor`);
        await giveSecondFactor(page, person);
    }
    await expect(page).toHaveURL(`${stage.frontendUrl}${path}`);
}

/**
 * Make an admin and sign the browser in as them at the frontend, with the password and the second factor,
 * so the admin's role powers are live.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @param {{ fixture?: string, method?: string, path?: string }} [options] The fixture and its method that
 *     make the admin (a system admin of the security screens' fixture by default), and the admin page to
 *     start from.
 * @returns {Promise<{ person: { type: string, publicId: string }, address: string, authenticatorSecret: string, recoveryCodes: string[] }>} The admin.
 */
export async function signInAsAdmin(page, request, { fixture = 'securityScreens', method = 'systemAdmin', path = '/admin' } = {}) {
    const admin = await makeAdmin(request, fixture, method);
    await signIn(page, admin, path);
    return admin;
}

/**
 * A member who holds no role, signed in at the frontend with a password alone.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @returns {Promise<{ person: { type: string, publicId: string }, address: string }>} The member.
 */
export async function signInAsMember(page, request) {
    const member = await runFixture(request, 'securityScreens', 'member', { password: PASSWORD });
    await signIn(page, member);
    return member;
}

/**
 * Give the fresh proof an action asked for: from the frontend's page that leads to it, through the
 * server's step with the admin's second factor, to the Finish press back on the frontend, which sends the
 * kept form. The page is left where that sending lands, for the spec to read.
 *
 * @param {import('@playwright/test').Page} page The page, sent to the frontend's page that leads to the proof.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 */
export async function giveFreshProof(page, admin) {
    await proveOnTheServer(page, admin);
    await expect(page.getByTestId('finishAction')).toBeVisible();
    await page.getByRole('button', { name: 'Finish' }).click();
}

/**
 * Give the fresh proof a page that only reads asked for: from the frontend's page that leads to it,
 * through the server's step, back to the page asked for with its query, which the frontend opens again
 * with no Finish to press, nothing having been typed.
 *
 * @param {import('@playwright/test').Page} page The page, sent to the frontend's page that leads to the proof.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 */
export async function giveFreshProofToRead(page, admin) {
    await proveOnTheServer(page, admin);
    await expect(page).toHaveURL(startsWith(`${stage.frontendUrl}/admin`));
}

/**
 * Follow the frontend's link to the server's proof page and give the second factor there, which sends
 * the browser back to the frontend.
 *
 * @param {import('@playwright/test').Page} page The page, sent to the frontend's page that leads to the proof.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 */
async function proveOnTheServer(page, admin) {
    await expect(page.getByTestId('giveProof')).toBeVisible();
    await page.getByRole('link', { name: 'Prove it is you' }).click();
    await expect(page).toHaveURL(startsWith(`${stage.serverUrl}/signIn/`));
    await expect(page.getByTestId('proof-action')).toBeVisible();
    await giveSecondFactor(page, admin);
    await expect(page).toHaveURL(startsWith(stage.frontendUrl));
}

/**
 * Open an admin page, make the checks every page owes, and see the admin menu. The pointer is moved off
 * the page first: left where the last press was, it can stand over a button of the page opened, which the
 * accessibility check would then read half-way through the kit's hover transition.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} path The page's path.
 */
export async function openAdminPage(page, path) {
    await page.mouse.move(0, 0);
    await openPage(page, path);
    await expect(page.getByTestId('adminNavigation')).toBeVisible();
}
