// The payments board (docs/design.md PAY-35, ADM-12, PAY-26, ADM-1), on a desktop and at 360 pixels: the
// To recover tab opens the board's Open view, a status is one press from Views, First due is set on the
// list's bar and sent by its one Apply, and the board passes the accessibility check. Working a case,
// logging a contact, holding it with a day and sending a reminder, needs a recovery case on the stage,
// which the stage's fixtures cannot make yet: that spec is marked to be written once a fixture makes one,
// and the frontend's own tests hold each page and act meanwhile.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuOffers, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/payments' };

for (const width of [null, NARROWEST]) {
    test(`the payments board opens on the open cases and filters them${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        if (width === null) {
            await menuOffers(page, 'Payments');
        }
        await page.getByTestId('paymentsFilter').getByRole('link', { name: 'To recover' }).click();
        await expect(page).toHaveURL(/\/admin\/recoveryCases\?standing=retrying%2CwaitingOnMember%2CwithAdmins&view=built-in-open$/);
        await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Open');
        await expect(page.getByTestId('recoveryCases')).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('views').locator('summary').click();
        await page.getByTestId('views').getByRole('link', { name: 'Waiting on member' }).click();
        await expect(page).toHaveURL(/\/admin\/recoveryCases\?standing=waitingOnMember&view=built-in-waiting-on-member$/);
        await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Waiting on member');

        // Nothing set on the bar is sent until Apply.
        if (width !== null) {
            await page.getByTestId('filtersOpen').click();
        }
        await page.getByTestId('pill-from').locator('summary').click();
        await page.getByTestId('pill-from').getByLabel('Until').fill('2030-01-31');
        await expect(page).not.toHaveURL(/until=/);
        await page.getByTestId('apply').click();
        await expect(page).toHaveURL(/\/admin\/recoveryCases\?standing=waitingOnMember&until=2030-01-31/);
        await expect(page.getByTestId('pill-from').locator('summary')).toHaveText('First due: until 31 Jan 2030');
        await expect(page.getByTestId('recoveryCases')).toBeVisible();
    });
}

test.fixme('a case is worked from the board: a contact logged, a hold with a day, and a reminder sent', async () => {
    // Needs a fixture that makes an open recovery case on the stage.
});
