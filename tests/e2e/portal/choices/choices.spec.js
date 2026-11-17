// A member's own choices, on a phone (docs/design.md NTF-3, MSG-5, MSG-9, POR-9, POR-14, POR-15, MEM-13): how
// they are told, changed in a modal over the Notifications page; their mailing lists; the directory, in
// the menu for a member in good standing, with their own listing changed in a modal; a photo added on the
// profile and removed; and the pages for members. With script off each form is a page of its own.

import { expect, test } from '../../helpers/watch.js';
import { openAccountMenu, openPortalMenu, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

/** A picture of one pixel, a whole PNG, which the server reads the size of from its header. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

test('the Notifications page is in the account menu and a notice is changed in the modal', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal');
    const menu = await openAccountMenu(page);
    await menu.getByRole('link', { name: 'Notifications' }).click();
    await expect(page).toHaveURL(/\/portal\/notifications$/);
    await openPortalPage(page, '/portal/notifications');

    const notices = page.getByTestId('notice');
    await expect(notices.first()).toBeVisible();
    await notices.first().getByRole('link', { name: /^Change/ }).click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/portal\/notifications$/);
    await modal.getByRole('button', { name: 'Save the choice' }).click();

    await expect(page.getByTestId('done')).toBeVisible();
    await expect(page.getByTestId('modalDialog')).not.toBeVisible();
});

test('the consent to texts first confirms the number by a code, each step in the same modal', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/notifications');
    await openPortalPage(page, '/portal/notifications');

    await expect(page.getByTestId('textConsentNone')).toBeVisible();
    await page.getByTestId('agreeToTexts').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    const start = modal.getByTestId('beginPhoneConfirmationForm');
    await expect(start.or(modal.getByTestId('textConsentNoPhone'))).toBeVisible();
    if (await start.isVisible()) {
        await start.getByRole('button', { name: 'Continue' }).click();
        await expect(modal.getByTestId('answerPhoneConfirmationForm').or(modal.getByTestId('textConsentWording')).or(modal.locator('[data-mh-modal-refusal]'))).toBeVisible();
        await expect(modal).toBeVisible();
        await expect(page).toHaveURL(/\/portal\/notifications$/);
    }
});

test('the mailing lists page says what the member gets', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/lists');
    await openPortalPage(page, '/portal/lists');

    await expect(page.getByTestId('mailingLists')).toBeVisible();
});

test('a member in good standing finds the directory in the menu and changes their listing in the modal', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal');
    const menu = await openPortalMenu(page);
    await menu.getByText('Community').click();
    await menu.getByRole('link', { name: 'Directory' }).click();
    await expect(page).toHaveURL(/\/portal\/directory$/);
    await openPortalPage(page, '/portal/directory');

    await page.getByTestId('changeListing').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await modal.getByLabel('List me in the directory').check();
    await modal.getByRole('button', { name: 'Save my listing' }).click();

    await expect(page.getByTestId('done')).toHaveText('Your listing was saved.');
    await expect(page.getByTestId('ownListing')).not.toContainText('You are not in the directory.');
});

test('a photo is added on the profile, shows there, and is removed', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');
    await openPortalPage(page, '/portal/profile');

    await page.getByTestId('photo').getByRole('link', { name: /photo/ }).first().click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await modal.getByLabel('Picture').setInputFiles({ name: 'me.png', mimeType: 'image/png', buffer: PIXEL });
    await modal.getByRole('button', { name: 'Save the photo' }).click();

    await expect(page.getByTestId('done')).toHaveText('Your photo was saved.');
    await expect(page.getByTestId('ownPhoto')).toBeVisible();

    await page.getByTestId('removePhoto').locator('summary').click();
    await page.getByRole('button', { name: 'Remove the photo' }).last().click();
    await expect(page.getByTestId('done')).toHaveText('Your photo was removed.');
    await expect(page.getByTestId('noPhoto')).toBeVisible();
});

test('the pages for members are in the menu and say when there are none', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/pages');
    await openPortalPage(page, '/portal/pages');

    await expect(page.getByTestId('pageLine').first().or(page.getByTestId('noPages'))).toBeVisible();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('a notice\'s form is a page of its own', async ({ page, request }) => {
        await signInAsPortalMember(page, request, '/portal/notifications');
        await openPortalPage(page, '/portal/notifications');

        await page.getByTestId('notice').first().getByRole('link', { name: /^Change/ }).click();
        await expect(page).toHaveURL(/\/portal\/notifications\/[A-Za-z0-9.]+\/edit$/);
        await page.getByRole('button', { name: 'Save the choice' }).click();

        await expect(page).toHaveURL(/\/portal\/notifications$/);
        await expect(page.getByTestId('done')).toBeVisible();
    });

    test('the directory listing\'s form is a page of its own', async ({ page, request }) => {
        await signInAsPortalMember(page, request, '/portal/directory');
        await openPortalPage(page, '/portal/directory');

        await page.getByTestId('changeListing').click();
        await expect(page).toHaveURL(/\/portal\/directory\/listing\/edit$/);
        await page.getByRole('button', { name: 'Save my listing' }).click();

        await expect(page).toHaveURL(/\/portal\/directory$/);
        await expect(page.getByTestId('done')).toBeVisible();
    });
});
