// The treasurer's page of instructor pay (docs/design.md INS-4, INS-5, INS-6), on a desktop and at 360
// pixels: the Waiting tab, with the lines grouped under each class, each passing the accessibility check;
// one line approved in place, its row gone; and another's amount changed in the modal, through the
// reauthentication the API asks, after which that instructor's rows of the class are gone. Then the
// treasurer approves a sample instructor's lines, records them on the Approved tab as paid by check in
// the modal, sees the card leave, and finds the payment under Paid with its reference. Each run makes a
// class of two instructors whose attendance is submitted with an arrangement set, so two lines wait for
// approval. Each press that the API may ask a reauthentication for answers the dialog only when it
// appears, so the spec runs with the prompt switched on and with it off.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { runFixture } from '../../helpers/fixtures.js';
import { answerReauthentication, menuOffers, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/instructorPay' };

/**
 * Answer the dialog that confirms it is you where the press brought it up, and go on where the press was
 * done without it: whichever comes first, the dialog or the notice that says the press was done.
 *
 * @param {import('@playwright/test').Page} page The page the press was made on.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 * @param {string|RegExp} done What the notice says once the press is done.
 */
async function answerIfAsked(page, admin, done) {
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog.or(page.getByTestId('notices').getByText(done))).toBeVisible();
    if (await dialog.isVisible()) {
        await answerReauthentication(page, admin);
    }
}

for (const width of [null, NARROWEST]) {
    test(`the treasurer approves one line and changes another's amount, and both leave Waiting${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        await runFixture(request, 'adminScreens', 'instructorPayClass');
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        const admin = await signInAsAdmin(page, request, AS_ADMIN);
        if (width === null) {
            await menuOffers(page, 'Instructor pay');
        }
        const waiting = page.getByTestId('waiting');
        await expect(waiting).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        const rows = waiting.getByTestId('waitingRow');
        const before = await rows.count();
        expect(before).toBeGreaterThanOrEqual(2);
        const address = page.url();

        const first = rows.first();
        const firstId = await first.getAttribute('id');
        await first.getByTestId('approve').click();
        await answerIfAsked(page, admin, 'is approved.');
        await expect(page.getByTestId('notices')).toContainText('is approved.');
        await expect(page.locator(`#${firstId}`)).toHaveCount(0);
        expect(page.url()).toBe(address);

        const second = rows.first();
        const secondId = await second.getAttribute('id');
        await second.getByTestId('changeAmount').click();
        const modal = page.getByTestId('modalDialog');
        await expect(modal).toBeVisible();
        await checkAccessibility(page);
        await modal.getByLabel('Amount').fill('40.00');
        await modal.getByLabel('Reason').fill('The class ran an hour short.');
        await modal.getByRole('button', { name: 'Save' }).click();
        await answerIfAsked(page, admin, 'is set and approved.');
        await expect(page.getByTestId('notices')).toContainText('is set and approved.');
        await expect(modal).toBeHidden();
        await expect(page.locator(`#${secondId}`)).toHaveCount(0);
        expect(page.url()).toBe(address);
        await checkNoSidewaysScroll(page);
    });
}

for (const width of [null, NARROWEST]) {
    test(`the treasurer records an instructor's approved lines as paid by check and finds the payment under Paid${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        await runFixture(request, 'adminScreens', 'instructorPayClass');
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        const admin = await signInAsAdmin(page, request, AS_ADMIN);
        const rows = page.getByTestId('waiting').getByTestId('waitingRow');
        const line = rows.filter({ hasText: 'Instructor Sample' }).first();
        const lineId = await line.getAttribute('id');
        await line.getByTestId('approve').click();
        await answerIfAsked(page, admin, 'is approved.');
        await expect(page.getByTestId('notices')).toContainText('is approved.');

        await page.getByRole('link', { name: 'Approved' }).click();
        const approved = page.getByTestId('approved');
        await expect(approved).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        const card = approved.getByTestId('dueCard').filter({ has: page.locator(`#${lineId}`) });
        await expect(card).toHaveCount(1);
        const cardId = await card.getAttribute('id');
        await card.getByTestId('recordPayment').click();
        const modal = page.getByTestId('modalDialog');
        await expect(modal).toBeVisible();
        await checkAccessibility(page);
        const reference = `${Date.now() % 1000000}`;
        await modal.getByLabel('Check', { exact: true }).check();
        await modal.getByLabel('Reference').fill(reference);
        await modal.getByRole('button', { name: 'Record' }).click();
        await answerIfAsked(page, admin, /Payment of .+ recorded\./);
        await expect(page.getByTestId('notices')).toContainText(/Payment of .+ recorded\./);
        await expect(modal).toBeHidden();
        await expect(page.locator(`#${cardId}`)).toHaveCount(0);

        await page.getByRole('link', { name: 'Paid' }).click();
        const paid = page.getByTestId('paid');
        await expect(paid).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        await expect(paid.getByTestId('paidRow').filter({ hasText: reference })).toContainText('Check');
    });
}
