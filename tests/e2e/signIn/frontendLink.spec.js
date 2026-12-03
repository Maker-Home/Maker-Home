// Links on the frontend, driven as a person does (docs/design.md API-13, SEC-16, SEC-20, SEC-32, D199):
// asking for a sign-in link is answered the same for an address on file and one that is not; the link,
// landing on the frontend, is opened, says whose sign-in it is and what a press would replace, and signs
// the browser in once; the address the browser is left at carries no secret, the landing sends no
// referrer, and a used link does not work; a press on a page drawn for one link, after another link landed
// in the same browser, signs nobody in and names the link open now; a reset link sets a new password,
// which then signs in where the old one no longer does; and a set-up link asks for a first password on the
// frontend and signs in.
//
// A link a message would carry is taken from the sign-in pages' fixture, which makes one as the pages do,
// at the path where it lands on a frontend: a new link leaves an older one working, so the one the page
// asked for is still good.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../helpers/watch.js';
import {
    frontendAddress, givePassword, PASSWORD, signInWithPassword, signOutOfThePortal, startsWith,
} from './frontendSignInPages.js';

/**
 * The secret a link's path carries in its query.
 *
 * @param {string} link The path with its query.
 * @returns {string} The secret.
 */
function secretOf(link) {
    return new URL(link, frontendAddress('/')).searchParams.get('secret') ?? '';
}

/**
 * Open a link on the frontend as its message would, and assert the landing passed it on at once to a page
 * whose address carries no secret, sending no referrer.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} link The link's path with its query.
 * @param {string} landsAt The path of the page it goes on to.
 */
async function openLink(page, link, landsAt) {
    expect(link, 'the link lands on the frontend').toMatch(/^\/signIn\/link\?secret=/);
    const response = await page.goto(link);
    await expect(page).toHaveURL(frontendAddress(landsAt));
    expect(page.url(), 'no secret is left in the address').not.toContain(secretOf(link));
    const landing = response?.request().redirectedFrom();
    expect(landing, 'the landing sends the browser on at once').toBeTruthy();
    const landed = await landing.response();
    expect(landed?.headers()['referrer-policy'], 'the landing sends no referrer').toBe('no-referrer');
}

test('asking for a link is answered the same for any address, and the link opened on the frontend says whose it is and signs in once', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withoutPassword');
    const askFor = async (address) => {
        await openPage(page, '/signIn');
        const form = page.getByRole('region', { name: 'With a link sent to your email' });
        await form.getByLabel('Email address').fill(address);
        await form.getByRole('button', { name: 'Send me a sign-in link' }).click();
        await expect(page).toHaveURL(frontendAddress('/signIn/linkSent'));
        return page.getByTestId('link-sent').innerText();
    };

    const known = await askFor(made.address);
    const unknown = await askFor(`nobody-${Date.now()}@example.org`);
    expect(unknown).toBe(known);
    await openPage(page, '/signIn/linkSent');

    const link = await runFixture(request, 'signInPages', 'link', { address: made.address, type: 'signIn', onFrontend: true });
    await openLink(page, link, '/signIn/emailedLink');
    await openPage(page, '/signIn/emailedLink');
    await expect(page.getByTestId('linkFor')).toContainText(made.address);
    await expect(page.getByTestId('linkReplaces')).toHaveCount(0);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(startsWith(frontendAddress('/')));
    await page.goto('/portal');
    await expect(page).toHaveURL(frontendAddress('/portal'));
    await expect(page.getByTestId('portalNavigation')).toBeVisible();

    await page.goto(link);
    await expect(page).toHaveURL(frontendAddress('/signIn/linkNotWorking'));
    await expect(page.getByTestId('linkNotWorking')).toBeVisible();
    expect(page.url()).not.toContain(secretOf(link));
});

test('a link opened in a browser signed in as someone else says that a press would replace that sign-in', async ({ page, request }) => {
    const signedIn = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    const other = await runFixture(request, 'signInPages', 'withoutPassword');
    await signInWithPassword(page, signedIn.address, PASSWORD);
    await expect(page).toHaveURL(frontendAddress('/portal'));

    const link = await runFixture(request, 'signInPages', 'link', { address: other.address, type: 'signIn', onFrontend: true });
    await openLink(page, link, '/signIn/emailedLink');

    await expect(page.getByTestId('linkFor')).toContainText(other.address);
    await expect(page.getByTestId('linkReplaces')).toBeVisible();
    await expect(page.getByTestId('linkReplaces')).not.toContainText(other.address);
});

test('a press on a page drawn for one link, after another link landed in the same browser, signs nobody in and names the link open now', async ({ page, request }) => {
    const first = await runFixture(request, 'signInPages', 'withoutPassword');
    const second = await runFixture(request, 'signInPages', 'withoutPassword');
    const firstLink = await runFixture(request, 'signInPages', 'link', { address: first.address, type: 'signIn', onFrontend: true });
    const secondLink = await runFixture(request, 'signInPages', 'link', { address: second.address, type: 'signIn', onFrontend: true });
    await openLink(page, firstLink, '/signIn/emailedLink');
    await expect(page.getByTestId('linkFor')).toContainText(first.address);

    const otherTab = await page.context().newPage();
    await openLink(otherTab, secondLink, '/signIn/emailedLink');
    await otherTab.close();
    await page.getByRole('button', { name: 'Sign in' }).click();

    await expect(page).toHaveURL(frontendAddress('/signIn/emailedLink'));
    await expect(page.getByTestId('anotherOpening')).toBeVisible();
    await expect(page.getByTestId('linkFor')).toContainText(second.address);
    await expect(page.getByTestId('linkFor')).not.toContainText(first.address);
    await page.goto('/portal');
    await expect(page, 'nobody was signed in').toHaveURL(startsWith(frontendAddress('/signIn')));
});

test('a reset link sets a new password, which then signs in where the old one no longer does', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withPassword', { password: PASSWORD });
    const newPassword = `a new password of its own ${Date.now()}`;

    await openPage(page, '/signIn');
    await page.getByRole('link', { name: 'Forgot your password?' }).click();
    await expect(page).toHaveURL(frontendAddress('/signIn/reset'));
    await openPage(page, '/signIn/reset');
    const form = page.getByTestId('resetForm');
    await form.getByLabel('Email address').fill(made.address);
    await form.getByRole('button', { name: 'Send me a reset link' }).click();
    await expect(page).toHaveURL(frontendAddress('/signIn/linkSent'));

    const link = await runFixture(request, 'signInPages', 'link', { address: made.address, type: 'reset', onFrontend: true });
    await openLink(page, link, '/signIn/newPassword');
    await openPage(page, '/signIn/newPassword');
    await page.getByTestId('newPasswordForm').getByLabel('New password').fill(newPassword);
    await page.getByTestId('newPasswordForm').getByRole('button', { name: 'Set password' }).click();
    await expect(page).toHaveURL(startsWith(frontendAddress('/')));
    expect(await page.content(), 'the new password is nowhere in the page').not.toContain(newPassword);
    await page.goto('/portal');
    await expect(page).toHaveURL(frontendAddress('/portal'));

    await signOutOfThePortal(page);
    expectErrorStatus(page, '/signIn/password', 422);
    await signInWithPassword(page, made.address, PASSWORD);
    await expect(page.getByTestId('signInError')).toBeVisible();
    await givePassword(page, made.address, newPassword);
    await expect(page).toHaveURL(frontendAddress('/portal'));
});

test('a set-up link opens on the frontend, which asks for a first password and signs in', async ({ page, request }) => {
    const made = await runFixture(request, 'signInPages', 'withoutPassword');
    const link = await runFixture(request, 'signInPages', 'link', { address: made.address, type: 'setUp', onFrontend: true });

    await openLink(page, link, '/signIn/newPassword');
    await openPage(page, '/signIn/newPassword');
    await expect(page.getByRole('heading', { name: 'Choose your password' })).toBeVisible();
    await page.getByLabel('New password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Set password' }).click();

    await expect(page).toHaveURL(startsWith(frontendAddress('/')));
    await page.goto(link);
    await expect(page).toHaveURL(frontendAddress('/signIn/linkNotWorking'));
});
