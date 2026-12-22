// What every spec of the admin screens shares: signing a person in at the frontend as a person does, on
// the frontend's own sign-in form with the password and, for an admin, its second factor step (docs/design.md
// SEC-2, SEC-59, API-13: a role's powers are live only in a sign-in session where a second factor was
// proven); and confirming it is you, in the one dialog the frontend draws over the page the action was
// pressed on, whose one answer sends the kept form, or, for a page that only reads, opens that page again.
// The browser never leaves the frontend for either.
//
// Each admin fixture answers the admin's authenticator secret and recovery codes. The server accepts a
// code of the time step now and of the one either side, each once, and the fixture's set-up used the
// code of its own step, so a spec types the next step's code and then the current one, and once both
// are used, a recovery code, each once. Nothing waits for the clock.
//
// The steps whose code the server has taken are kept in the run's folder, so a spec in a later worker,
// signed in through the setup project's stored state, does not offer a code the setup's sign-in used.
//
// The admin project's browser is signed in once, by the setup project (helpers/signIn.setup.js), and a
// spec reads that admin with signedInAdmin(). A spec that changes the admin's sign-in or what is kept for
// them signs a fresh admin in with signInAsAdmin(), in a context with no stored state.
//
// The guided tour of a list's bar starts by itself the first time a browser opens a list with the bar,
// and dims the page until it is closed. So an admin signed in here has it kept as taken, unless the spec
// asks for it, as the tour's own spec does.

import fs from 'node:fs';
import { authenticatorCode } from '../signIn/authenticatorCodes.js';
import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { readSignedIn, stage } from '../helpers/stage.js';
import { expect } from '../helpers/watch.js';

/** A password long enough for any account. */
export const PASSWORD = 'a sample password long enough';

/** What the browser keeps for the guided tour of a list's bar, and the version kept as taken. */
export const BAR_TOUR = { key: 'mhTour.listBar', version: '1' };

/** The length of an authenticator's time step, in milliseconds. */
const STEP_MILLISECONDS = 30_000;

/**
 * What one admin's second factor has given so far, kept in the run's folder by the app's secret: the time
 * steps whose code the server has accepted, and how many recovery codes are used.
 *
 * @param {string} secret The app's secret.
 * @returns {{ steps: Set<number>, recoveryCodesUsed: number }|undefined} What it gave; undefined for an
 *     admin not made with makeAdmin().
 */
function givenBy(secret) {
    let kept = {};
    try {
        kept = JSON.parse(fs.readFileSync(stage.secondFactorFile, 'utf8'));
    } catch {
        return undefined;
    }
    const one = kept[secret];
    return one === undefined ? undefined : { steps: new Set(one.steps), recoveryCodesUsed: one.recoveryCodesUsed };
}

/**
 * Keep what one admin's second factor has given.
 *
 * @param {string} secret The app's secret.
 * @param {{ steps: Set<number>, recoveryCodesUsed: number }} state What it gave.
 */
function keepGiven(secret, state) {
    let kept = {};
    try {
        kept = JSON.parse(fs.readFileSync(stage.secondFactorFile, 'utf8'));
    } catch {
        kept = {};
    }
    kept[secret] = { steps: [...state.steps], recoveryCodesUsed: state.recoveryCodesUsed };
    fs.writeFileSync(stage.secondFactorFile, JSON.stringify(kept));
}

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
    keepGiven(admin.authenticatorSecret, { steps: new Set([before, stepNow()]), recoveryCodesUsed: 0 });
    return admin;
}

/**
 * Fill in the admin's second factor in a form that offers it: a code of the admin's app the server has
 * not accepted yet, in the region for an app's code, or a recovery code when the app has none left in
 * this time step. Nothing is pressed.
 *
 * @param {import('@playwright/test').Locator | import('@playwright/test').Page} scope The form, the dialog or the page that holds the regions.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who gives it.
 * @returns {Promise<import('@playwright/test').Locator>} The region filled in, whose button sends it.
 */
export async function fillSecondFactor(scope, admin) {
    const state = givenBy(admin.authenticatorSecret);
    expect(state, 'the admin was made with makeAdmin()').toBeDefined();
    const now = stepNow();
    const step = [now + 1, now].find((candidate) => !state.steps.has(candidate));
    if (step !== undefined) {
        state.steps.add(step);
        keepGiven(admin.authenticatorSecret, state);
        const region = scope.getByRole('region', { name: 'With a code from your authenticator app' });
        await region.getByLabel('The code your app shows now').fill(authenticatorCode(admin.authenticatorSecret, step - now));
        return region;
    }
    const code = admin.recoveryCodes[state.recoveryCodesUsed];
    expect(code, 'the admin has a recovery code left').toBeDefined();
    state.recoveryCodesUsed += 1;
    keepGiven(admin.authenticatorSecret, state);
    const region = scope.getByRole('region', { name: 'With a recovery code' });
    await region.getByLabel('Recovery code', { exact: true }).fill(code);
    return region;
}

/**
 * Give the second factor where the frontend asks it: in the dialog that confirms it is you, where one is
 * open over the page, and pressing Confirm; otherwise on the step page after the password at sign-in,
 * pressing Continue.
 *
 * @param {import('@playwright/test').Page} page The page, on the step page or with the dialog open.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who gives it.
 */
export async function giveSecondFactor(page, admin) {
    const dialog = page.getByTestId('confirmDialog');
    const inDialog = (await dialog.count()) > 0;
    const region = inDialog ? await fillSecondFactor(dialog, admin) : await fillStepPage(page, admin);
    await region.getByRole('button', { name: inDialog ? 'Confirm' : 'Continue' }).click();
}

/**
 * Fill the second factor in on a step page, the server's or the frontend's: the one code field, or,
 * where the codes of this time step are used, Use a recovery code and its form.
 *
 * @param {import('@playwright/test').Page} page The step page.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who gives it.
 * @returns {Promise<import('@playwright/test').Locator>} The form filled in, whose button sends it.
 */
export async function fillStepPage(page, admin) {
    const state = givenBy(admin.authenticatorSecret);
    expect(state, 'the admin was made with makeAdmin()').toBeDefined();
    const now = stepNow();
    const step = [now + 1, now].find((candidate) => !state.steps.has(candidate));
    if (step !== undefined) {
        state.steps.add(step);
        keepGiven(admin.authenticatorSecret, state);
        const form = page.locator('form').filter({ has: page.getByLabel('Code from your authenticator app') });
        await form.getByLabel('Code from your authenticator app').fill(authenticatorCode(admin.authenticatorSecret, step - now));
        return form;
    }
    const code = admin.recoveryCodes[state.recoveryCodesUsed];
    expect(code, 'the admin has a recovery code left').toBeDefined();
    state.recoveryCodesUsed += 1;
    keepGiven(admin.authenticatorSecret, state);
    await page.getByRole('link', { name: 'Use a recovery code' }).click();
    const form = page.locator('form').filter({ has: page.getByLabel('Recovery code', { exact: true }) });
    await form.getByLabel('Recovery code', { exact: true }).fill(code);
    return form;
}

/**
 * Sign a person in at the frontend: from a page of it that needs a sign-in, through the frontend's own
 * sign-in form and, for a person with an authenticator app, its second factor step, back to that page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ address: string, authenticatorSecret?: string, recoveryCodes?: string[] }} person Who signs in.
 * @param {string} [path] The frontend's page to start from, which the browser comes back to.
 */
export async function signIn(page, person, path = '/admin') {
    await page.goto(path);
    await expect(page).toHaveURL(startsWith(`${stage.frontendUrl}/sign-in`));
    const form = page.locator('form[action$="/sign-in/password"]');
    await form.getByLabel('Email address').fill(person.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    if (person.authenticatorSecret !== undefined) {
        await expect(page).toHaveURL(startsWith(`${stage.frontendUrl}/sign-in/second-factor`));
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
 * @param {{ fixture?: string, method?: string, path?: string, barTour?: boolean }} [options] The fixture and
 *     its method that make the admin (a system admin of the security screens' fixture by default), the
 *     admin page to start from, and whether the guided tour of a list's bar is left to start by itself
 *     (kept as taken by default).
 * @returns {Promise<{ person: { type: string, publicId: string }, address: string, authenticatorSecret: string, recoveryCodes: string[] }>} The admin.
 */
export async function signInAsAdmin(page, request, { fixture = 'securityScreens', method = 'systemAdmin', path = '/admin', barTour = false } = {}) {
    const admin = await makeAdmin(request, fixture, method);
    if (!barTour) {
        await page.addInitScript(({ key, version }) => window.localStorage.setItem(key, version), BAR_TOUR);
    }
    await signIn(page, admin, path);
    return admin;
}

/**
 * The admin the setup project signed in, whose state the admin project's browser holds: open a page as
 * them and see it opened, not sent to sign in.
 *
 * @param {import('@playwright/test').Page} page The page, of a context with the admin's stored state.
 * @param {string} [path] The frontend's page to open.
 * @returns {Promise<{ person: { type: string, publicId: string }, address: string, authenticatorSecret: string, recoveryCodes: string[] }>} The admin.
 */
export async function signedInAdmin(page, path = '/admin') {
    await page.goto(path);
    await expect(page).toHaveURL(`${stage.frontendUrl}${path}`);
    return readSignedIn().admin;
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
 * Give the reauthentication an action asked for: in the dialog the frontend drew over the page the action was
 * pressed on, with the admin's second factor and one press of Confirm, which sends the kept form. The page
 * is left where that sending lands, for the spec to read.
 *
 * @param {import('@playwright/test').Page} page The page, with the dialog open.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 */
export async function answerReauthentication(page, admin) {
    await answerTheDialog(page, admin);
}

/**
 * Give the reauthentication an action asked for where it is asked: the browser of a stored sign-in may
 * hold a standing reauthentication another spec gave, and then the action is done with nothing asked.
 * Waits for the dialog or for what shows the action done, whichever comes.
 *
 * @param {import('@playwright/test').Page} page The page, the action pressed.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 * @param {import('@playwright/test').Locator} done What the page shows once the action is done.
 */
export async function answerReauthenticationIfAsked(page, admin, done) {
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog.or(done).first()).toBeVisible();
    if (await dialog.isVisible()) {
        await answerTheDialog(page, admin);
    }
}

/**
 * Give the reauthentication a page that only reads asked for: in the dialog over that page, whose one answer
 * opens the page asked for again with its query, nothing having been typed.
 *
 * @param {import('@playwright/test').Page} page The page, with the dialog open.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 */
export async function answerReauthenticationToRead(page, admin) {
    await answerTheDialog(page, admin);
    await expect(page).toHaveURL(startsWith(`${stage.frontendUrl}/admin`));
}

/**
 * Answer the dialog that confirms it is you, which says in the server's words what is about to be done,
 * with the admin's second factor, and see it gone once the answer is taken. The browser stays on the
 * frontend throughout.
 *
 * @param {import('@playwright/test').Page} page The page, with the dialog open.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 */
async function answerTheDialog(page, admin) {
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('reauthentication-action')).not.toBeEmpty();
    await giveSecondFactor(page, admin);
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await expect(page).toHaveURL(startsWith(stage.frontendUrl));
}

/**
 * An entry of the admin menu, ready to press: on a phone the menu's sheet is opened first, and an entry in
 * a closed group has its group opened. A group is a <details> element, so an entry in a closed one is not
 * visible, and a locator that looks only at what is shown would call it absent.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} name What the entry says.
 * @returns {Promise<import('@playwright/test').Locator>} The entry's link, visible.
 */
export async function menuLink(page, name) {
    const menu = page.getByTestId('adminNavigation');
    if (!(await menu.isVisible())) {
        await page.getByRole('link', { name: 'Show the menu' }).click();
    }
    const link = menu.getByRole('link', { name, exact: true, includeHidden: true });
    // The inner locator of `has` is queried inside each group, so it starts from the page and not the menu.
    const group = menu.locator('details.mh-menu__group').filter({ has: page.getByRole('link', { name, exact: true, includeHidden: true }) });
    if ((await group.count()) > 0 && (await group.getAttribute('open')) === null) {
        await group.locator('summary').click();
    }
    await expect(link).toBeVisible();
    return link;
}

/**
 * How many entries of the admin menu say a name, whether shown or folded in a closed group or a phone's
 * closed sheet.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} name What the entry says.
 * @returns {Promise<number>} The count: 1 where the menu offers it, 0 where it does not.
 */
export async function menuOffers(page, name) {
    return page.getByTestId('adminNavigation').getByRole('link', { name, exact: true, includeHidden: true }).count();
}

/**
 * Open an admin page, make the checks every page owes, and see the admin menu.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} path The page's path.
 */
export async function openAdminPage(page, path) {
    await openPage(page, path);
    await expect(page.getByTestId('adminNavigation')).toBeVisible();
}
