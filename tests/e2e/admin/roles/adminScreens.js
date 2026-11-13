// What the specs of the admin screens for roles, keys, clients, sessions and limits share: signing a
// person in at the frontend through the server's sign-in pages, with a password and, for an admin, the
// code of the authenticator app the fixture set up (the securityScreens fixture), and giving a fresh proof
// on the server's proof page and coming back to finish the action. Every frontend page is opened through
// openPage, so each passes the accessibility check at the project's width and at 360 pixels.

import crypto from 'node:crypto';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect } from '../../helpers/watch.js';

/** A password long enough for any account. */
export const PASSWORD = 'a sample password long enough';

/**
 * The code an authenticator app shows now for a secret (RFC 6238: thirty seconds, six digits, SHA-1),
 * as the person's phone works it out.
 *
 * @param {string} secret The app's secret, in base32.
 * @param {number} [offsetSteps] Steps after now, for a code not yet used.
 * @returns {string} The code.
 */
export function authenticatorCode(secret, offsetSteps = 0) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const character of secret.replace(/=+$/, '').toUpperCase()) {
        bits += alphabet.indexOf(character).toString(2).padStart(5, '0');
    }
    const key = Buffer.from(bits.match(/.{8}/g).map((byte) => parseInt(byte, 2)));
    const step = Math.floor(Date.now() / 1000 / 30) + offsetSteps;
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(step));
    const digest = crypto.createHmac('sha1', key).update(counter).digest();
    const offset = digest[digest.length - 1] & 0x0f;
    const number = (digest.readUInt32BE(offset) & 0x7fffffff) % 1000000;
    return String(number).padStart(6, '0');
}

/** How many codes a spec has typed, so each is one the app has not used yet. */
let codesTyped = 0;

/**
 * Type the next code of the admin's app where the sign-in pages ask for one.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} secret The app's secret.
 */
async function giveCode(page, secret) {
    await page.getByLabel(/code/i).first().fill(authenticatorCode(secret, codesTyped));
    codesTyped += 1;
    await page.getByRole('button', { name: /continue|confirm|prove|sign in/i }).first().click();
}

/**
 * Sign a person in at the frontend: from an admin page, through the server's sign-in page, back.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ address: string, authenticatorSecret?: string }} person Who signs in.
 * @param {string} [path] The admin page to start from.
 */
export async function signIn(page, person, path = '/admin') {
    await page.goto(path);
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(person.address);
    await form.getByLabel('Password').fill(PASSWORD);
    await form.getByRole('button', { name: 'Sign in' }).click();
    if (person.authenticatorSecret !== undefined) {
        await giveCode(page, person.authenticatorSecret);
    }
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}${path}`));
}

/**
 * A system admin, signed in at the frontend.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @param {string} [path] The admin page to start from.
 * @returns {Promise<{ person: object, address: string, authenticatorSecret: string }>} The admin.
 */
export async function signInAsAdmin(page, request, path = '/admin') {
    const admin = await runFixture(request, 'securityScreens', 'systemAdmin', { password: PASSWORD });
    await signIn(page, admin, path);
    return admin;
}

/**
 * A member who holds no role, signed in at the frontend.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<{ person: object, address: string }>} The member.
 */
export async function signInAsMember(page, request) {
    const member = await runFixture(request, 'securityScreens', 'member', { password: PASSWORD });
    await signIn(page, member);
    return member;
}

/**
 * Give the fresh proof the action asked for: from the frontend's page that leads to it, on the server's
 * proof page, then press Finish back on the frontend. The action is sent again, as typed, and the page it
 * lands on is the one the spec then reads.
 *
 * @param {import('@playwright/test').Page} page The page, on the frontend's page that leads to the proof.
 * @param {string} secret The admin's app secret.
 */
export async function giveFreshProof(page, secret) {
    await expect(page.getByTestId('giveProof')).toBeVisible();
    await page.getByRole('link', { name: 'Prove it is you' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.serverUrl}/`));
    await giveCode(page, secret);
    await expect(page.getByTestId('finishAction')).toBeVisible();
    await page.getByRole('button', { name: 'Finish' }).click();
}

/**
 * Open an admin page and make the checks every page owes.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} path The page's path.
 */
export async function openAdminPage(page, path) {
    await openPage(page, path);
    await expect(page.getByTestId('adminNavigation')).toBeVisible();
}
