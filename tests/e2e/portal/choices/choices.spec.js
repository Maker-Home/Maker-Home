// A member's own choices, on a phone (docs/design.md NTF-3, MSG-5, MSG-9, POR-9, POR-15, MEM-13): how
// they are told, changed in a modal over the Notifications page; their mailing lists; a photo added on the
// profile and removed; and the documents for members. Each save and each press acts in place
// (public/assets/parts.js): a mark set on the window before it survives, so the page was not loaded
// again, and a notice says what was done. With script off each form is a page of its own.

import { expect, test } from '../../helpers/watch.js';
import { openAccountMenu, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

/**
 * Set the mark on the window that a load of the page would clear.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function mark(page) {
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
}

/**
 * Whether the page was loaded again since the mark was set.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<boolean>}
 */
async function notLoaded(page) {
    return page.evaluate(() => window.mhNotLoaded === true);
}

/** A picture of one pixel, a whole PNG, which the server reads the size of from its header. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

test('the Notifications page is in the account menu and a notice is changed in the modal', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal');
    const menu = await openAccountMenu(page);
    await menu.getByRole('link', { name: 'Notifications' }).click();
    await expect(page).toHaveURL(/\/portal\/notifications$/);
    await openPortalPage(page, '/portal/notifications');

    const notices = page.locator('#noticeChoices').getByTestId('notice');
    await expect(notices.first()).toBeVisible();
    await mark(page);
    await notices.first().getByRole('link', { name: /^Edit/ }).click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/portal\/notifications$/);
    await modal.getByRole('button', { name: 'Save the choice' }).click();

    await expect(page.locator('.mh-notices').getByTestId('notice').filter({ hasText: /now goes by|is now off/ })).toBeVisible();
    await expect(page.getByTestId('modalDialog')).not.toBeVisible();
    expect(await notLoaded(page)).toBe(true);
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

test('the mailing lists page says what the member gets, and Join or Leave acts in place', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/lists');
    await openPortalPage(page, '/portal/lists');

    await expect(page.getByTestId('mailingLists')).toBeVisible();
    const press = page.getByTestId('mailingListForm').first();
    if (await press.count() === 0) {
        return;
    }
    await mark(page);
    await press.getByRole('button').click();
    await expect(page.getByTestId('notice').filter({ hasText: /^You (joined|left) / })).toBeVisible();
    expect(await notLoaded(page)).toBe(true);
});

test('a photo is added with the details, shows on the profile, and is removed the same way', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');
    await openPortalPage(page, '/portal/profile');

    await mark(page);
    await page.getByTestId('editDetails').click();
    let modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await modal.getByLabel('Picture').setInputFiles({ name: 'me.png', mimeType: 'image/png', buffer: PIXEL });
    await modal.getByRole('button', { name: 'Save the details' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'Your details were saved.' })).toBeVisible();
    await expect(page.getByTestId('ownPhoto')).toBeVisible();
    expect(await notLoaded(page)).toBe(true);

    await page.getByTestId('editDetails').click();
    modal = page.getByTestId('modalDialog');
    await modal.getByLabel('Remove my photo').check();
    await modal.getByRole('button', { name: 'Save the details' }).click();
    await expect(page.getByTestId('noPhoto')).toBeVisible();
    expect(await notLoaded(page)).toBe(true);
});

test('the documents for members are in the menu and say when there are none', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/documents');
    await openPortalPage(page, '/portal/documents');

    await expect(page.getByTestId('pageLine').first().or(page.getByTestId('courseCard').first()).or(page.getByTestId('noPages'))).toBeVisible();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('a notice\'s form is a page of its own', async ({ page, request }) => {
        await signInAsPortalMember(page, request, '/portal/notifications');
        await openPortalPage(page, '/portal/notifications');

        await page.getByTestId('notice').first().getByRole('link', { name: /^Edit/ }).click();
        await expect(page).toHaveURL(/\/portal\/notifications\/[A-Za-z0-9.]+\/edit$/);
        await page.getByRole('button', { name: 'Save the choice' }).click();

        await expect(page).toHaveURL(/\/portal\/notifications$/);
        await expect(page.getByTestId('notices').getByTestId('notice')).toBeVisible();
    });
});
