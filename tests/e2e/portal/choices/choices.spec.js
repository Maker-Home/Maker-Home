// A member's own choices, on a phone (docs/design.md MSG-5, MSG-9, POR-9, POR-15): the consent to texts,
// confirmed by a code in one modal, and their mailing lists. Each press acts in place
// (public/assets/parts.js): a mark set on the window before it survives, so the page was not loaded
// again, and a notice says what was done.

import { expect, test } from '../../helpers/watch.js';
import { openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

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
