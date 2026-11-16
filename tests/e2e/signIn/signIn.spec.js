// The server's sign-in pages, driven as a person does (docs/design.md API-13, SEC-16, SEC-18, SEC-20,
// SEC-21, SEC-32, OPS-31): signing in with a password, with an emailed link, the same answer for an
// address nobody signs in with, setting a first password from a set-up link, and signing out. Every page
// passes the sign-in pages' checks (signInPages.js), and nothing reaches the console.
//
// A link a message would carry is taken from the sign-in pages' fixture, which makes one as the pages do:
// a new link leaves an older one working, so the one the page asked for is still good.

import { runFixture } from '../helpers/fixtures.js';
import { expect, test } from '../helpers/watch.js';
import { checkSignInPage, expectOneCookie, openSignInPage, serverAddress } from './signInPages.js';

/** A password long enough for any account. */
const PASSWORD = 'a sample password long enough';

/**
 * Sign the browser in with a password on the sign-in page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} address The address typed.
 * @param {string} password The password typed.
 */
async function signInWithPassword(page, address, password) {
    await openSignInPage(page, '/signIn');
    const form = page.getByRole('region', { name: 'With your password' });
    await form.getByLabel('Email address').fill(address);
    await form.getByLabel('Password').fill(password);
    await form.getByRole('button', { name: 'Sign in' }).click();
}

test('a password signs the browser in, and the security page shows who it is', async ({ page, context, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });

    await signInWithPassword(page, made.address, PASSWORD);

    await expect(page).toHaveURL(serverAddress('/signIn/security'));
    await expect(page.getByTestId('signed-in-as')).toBeVisible();
    await checkSignInPage(page, null);
    await expectOneCookie(context);
});

test('a wrong password and an address nobody signs in with are told the same, and nobody is signed in', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });

    await signInWithPassword(page, made.address, 'not the password at all');
    const wrong = await page.getByTestId('errors').innerText();
    await checkSignInPage(page, null);
    await signInWithPassword(page, `nobody-${Date.now()}@example.org`, 'not the password at all');
    const unknown = await page.getByTestId('errors').innerText();

    expect(unknown).toBe(wrong);
    await page.goto(serverAddress('/signIn/security'));
    await expect(page).toHaveURL(serverAddress('/signIn'));
});

test('asking for a link is answered the same for a known and an unknown address, and the link signs in once', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withoutPassword');
    const askFor = async (address) => {
        await openSignInPage(page, '/signIn');
        const form = page.getByRole('region', { name: 'With a link sent to your email' });
        await form.getByLabel('Email address').fill(address);
        await form.getByRole('button', { name: 'Send me a sign-in link' }).click();
        await expect(page).toHaveURL(serverAddress('/signIn/linkSent'));
        return page.getByTestId('link-sent').innerText();
    };

    const known = await askFor(made.address);
    const unknown = await askFor(`nobody-${Date.now()}@example.org`);
    expect(unknown).toBe(known);
    await checkSignInPage(page, null);

    const link = await runFixture(request, 'signInPages', 'link', { address: made.address, type: 'signIn' });
    await page.goto(serverAddress(link));
    await expect(page).toHaveURL(serverAddress('/signIn/emailedLink'));
    await checkSignInPage(page, null);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security'));

    await page.goto(serverAddress(link));
    await expect(page).toHaveURL(serverAddress('/signIn/linkNotWorking'));
    await expect(page.getByTestId('link-not-working')).toBeVisible();
});

test('a set-up link lets a person choose a first password, which then signs them in', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withoutPassword');
    const link = await runFixture(request, 'signInPages', 'link', { address: made.address, type: 'setUp' });

    await page.goto(serverAddress(link));
    await expect(page).toHaveURL(serverAddress('/signIn/newPassword'));
    await expect(page.getByRole('heading', { name: 'Set your password' })).toBeVisible();
    await checkSignInPage(page, null);
    await page.getByLabel('New password').fill(PASSWORD);
    await page.getByLabel('The same password again').fill(PASSWORD);
    await page.getByRole('button', { name: 'Save the password and sign in' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/security'));

    await page.getByRole('link', { name: 'Sign out' }).click();
    await page.getByRole('button', { name: 'Sign out' }).click();
    await signInWithPassword(page, made.address, PASSWORD);
    await expect(page).toHaveURL(serverAddress('/signIn/security'));
});

test('signing out ends the browser\'s sign-in, and the security page asks to sign in again', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    await signInWithPassword(page, made.address, PASSWORD);
    await expect(page).toHaveURL(serverAddress('/signIn/security'));

    await page.getByRole('link', { name: 'Sign out' }).click();
    await expect(page).toHaveURL(serverAddress('/signIn/signOut'));
    await checkSignInPage(page, null);
    await page.getByRole('button', { name: 'Sign out' }).click();

    await expect(page.getByTestId('signed-out')).toBeVisible();
    await page.goto(serverAddress('/signIn/security'));
    await expect(page).toHaveURL(serverAddress('/signIn'));
});
