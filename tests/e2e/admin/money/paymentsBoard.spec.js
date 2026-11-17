// The payments board (docs/design.md PAY-35, ADM-12, PAY-26), on a desktop and at 360 pixels: the board
// opens on the open cases from the Money menu, its chips and filters change the list, and it passes the
// accessibility check. Working a case, logging a contact, holding it with a day and sending a reminder,
// needs a recovery case on the stage, which the stage's fixtures cannot make yet: that spec is marked to
// be written once a fixture makes one, and the frontend's own tests hold each page and act meanwhile.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuOffers, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/recoveryCases' };

for (const width of [null, NARROWEST]) {
    test(`the payments board lists the open cases and filters them${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        if (width === null) {
            await menuOffers(page, 'Payments board');
        }
        await expect(page.getByTestId('recoveryCases')).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        await page.getByTestId('statusChips').getByRole('link', { name: 'Recovered' }).click();
        await expect(page).toHaveURL(/\/admin\/recoveryCases\?status=recovered$/);
        await expect(page.getByTestId('recoveryCases')).toBeVisible();
    });
}

test.fixme('a case is worked from the board: a contact logged, a hold with a day, and a reminder sent', async () => {
    // Needs a fixture that makes an open recovery case on the stage.
});
