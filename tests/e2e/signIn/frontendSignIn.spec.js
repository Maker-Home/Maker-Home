// Signing in on the frontend's own form, driven as a person does (docs/design.md API-13, API-16, SEC-7,
// SEC-16, SEC-18, SEC-19, D199): a password signs the browser in and it comes back to the page it asked
// for; a wrong password and an address nobody signs in with are told the same, in one sentence drawn
// once, and the password typed is never drawn back; after the free wrong guesses the next one waits, and the right password goes through
// once the wait is over; the browser holds the frontend's two cookies and none of the server's; signing
// out signs the browser out, and the next page asks again. The registration panel's sign-in comes back to
// the page it was on, a refusal with the form empty. A person signing in here never visits the
// server's host: the frontend passes what was typed to the API.
//
// A refused form may be drawn again in place with its refusal's status, which the browser logs as an
// error of its own; each test says so for the form's address first (helpers/watch.js).

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expectFrontendCookies } from '../helpers/smoke.js';
import { stage } from '../helpers/stage.js';
import { expect, expectErrorStatus, test } from '../helpers/watch.js';
import { openAccountMenu } from '../portal/shell/portalPages.js';
import {
    frontendAddress, givePassword, PASSWORD, serverVisits, signInWithPassword, signOutOfThePortal, startsWith,
} from './frontendSignInPages.js';

/** A password nobody has. */
const WRONG = 'not the password at all, typed';

/** The address the sign-in form posts its password to. */
const PASSWORD_FORM = '/signIn/password';

test('a password signs the browser in on the frontend, back to the page asked for, with the frontend\'s two cookies and no visit to the server', async ({ page, context, request }) => {
    const visits = serverVisits(context);
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });

    await openPage(page, '/');
    await page.getByTestId('signInLink').click();
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn')));
    await page.goto('/portal/security');
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn')));
    await openPage(page, new URL(page.url()).pathname + new URL(page.url()).search);
    await expect(page.getByTestId('signInForm')).toBeVisible();
    await expect(page.getByRole('region', { name: 'With a link sent to your email' })).toBeVisible();
    await givePassword(page, made.address, PASSWORD);

    await expect(page).toHaveURL(frontendAddress('/portal/security'));
    await expect((await openAccountMenu(page)).getByRole('button', { name: 'Sign out' })).toBeVisible();
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
    await expectFrontendCookies(context, stage);
    expect(visits, 'the browser never went to the server').toEqual([]);
});

test('a wrong password and an address nobody signs in with are told the same, and the password typed is not drawn back', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    expectErrorStatus(page, PASSWORD_FORM, 422);
    const form = page.getByRole('region', { name: 'With your password' });

    await openPage(page, '/signIn');
    await givePassword(page, made.address, WRONG);
    await expect(page.getByTestId('signInError')).toBeVisible();
    const wrong = await page.getByTestId('signInError').innerText();
    const sentence = await page.getByTestId('signInError').getByRole('heading').innerText();
    expect(wrong.split(sentence).length - 1, 'the server\'s sentence is drawn once').toBe(1);
    await expect(form.getByLabel('Password')).toHaveValue('');
    await expect(form.getByLabel('Email address')).toHaveValue(made.address);
    expect(await page.content(), 'the password typed is nowhere in the page').not.toContain(WRONG);

    await openPage(page, '/signIn');
    await givePassword(page, `nobody-${Date.now()}@example.org`, WRONG);
    await expect(page.getByTestId('signInError')).toBeVisible();
    expect(await page.getByTestId('signInError').innerText()).toBe(wrong);
    expect(await page.content()).not.toContain(WRONG);

    await page.goto('/portal');
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn')));
});

test('past the free wrong guesses the next one waits, and the right password goes through once the wait is over', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    expectErrorStatus(page, PASSWORD_FORM, 422);
    expectErrorStatus(page, PASSWORD_FORM, 429);

    await page.goto('/signIn');
    await givePassword(page, made.address, WRONG);
    const wrong = await page.getByTestId('signInError').innerText();
    // Five wrong guesses cost nothing; the next claims a wait of two seconds, and the one after is held.
    let held = '';
    for (let guesses = 1; guesses < 10 && held === ''; guesses += 1) {
        await page.goto('/signIn');
        await givePassword(page, made.address, WRONG);
        const said = await page.getByTestId('signInError').innerText();
        held = said === wrong ? '' : said;
    }
    expect(held, 'a guess past the free ones is told to wait').not.toBe('');

    await expect(async () => {
        await page.goto('/portal');
        if (page.url() !== frontendAddress('/portal')) {
            await givePassword(page, made.address, PASSWORD);
        }
        await expect(page).toHaveURL(frontendAddress('/portal'), { timeout: 1_000 });
    }).toPass({ intervals: [500], timeout: 8_000 });
    await expect(page.getByTestId('pageTitle')).toHaveText('Home');
});

test('signing out signs the browser out on the frontend, and the next page asks to sign in again', async ({ page, context, request }) => {
    const visits = serverVisits(context);
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    await signInWithPassword(page, made.address, PASSWORD);
    await expect(page).toHaveURL(frontendAddress('/portal'));

    await signOutOfThePortal(page);

    await page.goto('/portal');
    await expect(page).toHaveURL(startsWith(frontendAddress('/signIn')));
    await expect(page.getByRole('region', { name: 'With your password' })).toBeVisible();
    expect(visits, 'the browser never went to the server').toEqual([]);
});

test('the registration panel\'s sign-in comes back to the page it was on: a refusal with the form empty, then signed in with the member\'s side alone', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    const panel = page.getByTestId('registerSample');
    const member = panel.getByTestId('registerSampleMember');

    await openPage(page, '/components/register');
    await member.getByLabel('Email address').fill(made.address);
    await member.getByLabel('Password').fill(WRONG);
    await member.getByRole('button', { name: 'Sign in' }).click();

    await expect(page).toHaveURL(frontendAddress('/components/register#registerSample'));
    await expect(member.getByTestId('signInError')).toBeVisible();
    await expect(member.getByLabel('Email address')).toHaveValue('');
    await expect(member.getByLabel('Password')).toHaveValue('');
    expect(await page.content(), 'nothing typed is drawn back').not.toContain(WRONG);
    expect(await page.content()).not.toContain(made.address);

    await member.getByLabel('Email address').fill(made.address);
    await member.getByLabel('Password').fill(PASSWORD);
    await member.getByRole('button', { name: 'Sign in' }).click();

    await expect(page).toHaveURL(frontendAddress('/components/register#registerSample'));
    await expect(panel.getByTestId('registerSampleNonmember')).toHaveCount(0);
    await expect(member.getByRole('button', { name: 'Register and pay $160.00' })).toBeVisible();
    await expect(member.getByLabel('Password')).toHaveCount(0);
});
