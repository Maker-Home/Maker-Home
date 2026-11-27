// The admin's money pages act in place (docs/codingStandards.md, Pages: a press acts in place;
// public/assets/parts.js), tried on a discount code, on a desktop and at 360 pixels. A code is created in
// its modal, whose save leads on to the code's own page. There a mark is set on the window, and its
// surviving each press proves the page was not loaded again: Edit's save closes the modal into the
// redrawn summary, and End now, confirmed in the dialog, redraws the head without End now and the
// summary with the day it ended, each with a notice. The presses that move money keep their "are you
// sure" and, where the API asks it, the dialog that confirms it is you, which loads its page whole; the
// frontend's own tests hold each of them in place (tests/Feature/Admin/Money/MoneyInPlaceTest.php).

import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/discountCodes' };

/**
 * Whether the page was loaded again since the mark was set.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<boolean>}
 */
async function notLoaded(page) {
    return page.evaluate(() => window.mhNotLoaded === true);
}

for (const width of [null, NARROWEST]) {
    test(`a discount code is edited and ended in place${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        const code = ownWord('IP').toUpperCase();

        await page.getByTestId('createCode').click();
        const modal = page.getByTestId('modalDialog');
        await expect(modal).toBeVisible();
        await modal.getByLabel('Code').fill(code);
        await modal.getByLabel('Description').fill('A sample discount');
        await modal.getByLabel('Amount, in USD').fill('5');
        await modal.getByRole('button', { name: 'Create the code' }).click();
        await expect(page.getByTestId('codeStatus')).toBeVisible();
        await expect(page).toHaveURL(/\/admin\/discountCodes\/[A-Za-z0-9]+$/);
        await page.evaluate(() => {
            window.mhNotLoaded = true;
        });

        await page.getByTestId('editCode').click();
        await expect(modal).toBeVisible();
        await modal.getByLabel('Description').fill('A sample discount, edited');
        await modal.getByRole('button', { name: 'Save' }).click();
        await expect(modal).toBeHidden();
        await expect(page.getByTestId('notice').filter({ hasText: `The code ${code} is saved.` })).toBeVisible();
        await expect(page.getByTestId('summary')).toContainText('A sample discount, edited');
        expect(await notLoaded(page), 'no load of the page').toBe(true);

        await page.getByTestId('more').locator(':scope > summary').click();
        await page.getByTestId('endCode').getByText('End now', { exact: true }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'End now' }).click();
        await expect(page.getByTestId('notice').filter({ hasText: `The code ${code} is ended.` })).toBeVisible();
        await expect(page.getByTestId('codeStatus')).toHaveText('Ended');
        await expect(page.getByTestId('endCode')).toHaveCount(0);
        await expect(page.getByTestId('endedAt')).toBeVisible();
        expect(await notLoaded(page), 'no load of the page').toBe(true);
        await checkNoSidewaysScroll(page);
    });
}
