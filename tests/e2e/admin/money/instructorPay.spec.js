// The treasurer's page of instructor pay (docs/design.md INS-4, INS-5), on a desktop and at 360 pixels:
// the Waiting tab, with the lines grouped under each class, each passing the accessibility check; one
// line approved in place, its row gone; and another's amount changed in the modal, through the
// reauthentication the API asks, after which that instructor's rows of the class are gone. Each needs
// two lines that wait for approval, of two instructors or two classes, which the stage's fixtures cannot
// make yet (a class whose attendance is submitted with an arrangement set): the spec is marked to be run
// once a fixture makes them, and the frontend's own tests hold the page meanwhile.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, menuOffers, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/instructorPay' };

for (const width of [null, NARROWEST]) {
    test.fixme(`the treasurer approves one line and changes another's amount, and both leave Waiting${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        // Needs a fixture that submits the attendance of a class with an arrangement set, so two lines wait.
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
        await answerReauthentication(page, admin);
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
        await answerReauthentication(page, admin);
        await expect(page.getByTestId('notices')).toContainText('is set and approved.');
        await expect(modal).toBeHidden();
        await expect(page.locator(`#${secondId}`)).toHaveCount(0);
        expect(page.url()).toBe(address);
        await checkNoSidewaysScroll(page);
    });
}
