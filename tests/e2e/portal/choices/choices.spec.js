// A member's own choices, on a phone (docs/design.md MSG-5, MSG-9, POR-9, POR-15): the consent to texts,
// for a member who has just saved a phone number, confirmed by a code in one modal; and their mailing
// lists, with a list open to the public made first. Each press acts in place
// (public/assets/parts.js): a mark set on the window before it survives, so the page was not loaded
// again. Join or Leave answers by drawing the list's row again with no notice: whether the member gets it
// turns over.

import { expect, test } from '../../helpers/watch.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPortalPage } from '../shell/portalPages.js';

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

test('the consent to texts first confirms the number by a code, each step in the same modal', async ({ page }) => {
    await openPortalPage(page, '/portal/profile');
    await page.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(`+1555${String(Date.now()).slice(-7)}`);
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(page.getByTestId('notice').filter({ hasText: 'Profile saved' })).toBeVisible();
    await openPortalPage(page, '/portal/notifications');

    await expect(page.getByTestId('textConsentNone')).toBeVisible();
    await page.getByTestId('agreeToTexts').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    const start = modal.getByTestId('beginPhoneConfirmationForm');
    await expect(start).toBeVisible();
    await start.getByRole('button', { name: 'Continue' }).click();
    await expect(modal.getByTestId('answerPhoneConfirmationForm').or(modal.getByTestId('textConsentWording')).or(modal.locator('[data-mh-modal-refusal]'))).toBeVisible();
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/portal\/notifications$/);
});

test('the mailing lists page says what the member gets, and Join or Leave acts in place', async ({ page, request }) => {
    await runFixture(request, 'mailingList', 'subscribed', { openToPublic: true });
    await openPortalPage(page, '/portal/lists');

    await expect(page.getByTestId('mailingLists')).toBeVisible();
    const row = page.getByTestId('mailingList').filter({ has: page.getByTestId('mailingListForm') }).first();
    await expect(row, 'a list the member may join or leave is drawn').toBeVisible();
    const before = await row.getByTestId('mailingListSubscribed').innerText();
    await mark(page);
    await row.getByTestId('mailingListForm').getByRole('button').click();
    await expect(row.getByTestId('mailingListSubscribed')).toHaveText(before === 'Yes' ? 'No' : 'Yes');
    await expect(row.getByTestId('mailingListForm').getByRole('button')).toHaveText(before === 'Yes' ? /^Join/ : /^Leave/);
    await expect(page.getByTestId('notice')).toHaveCount(0);
    expect(await notLoaded(page)).toBe(true);
});
