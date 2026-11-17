// The admin's disputes and refunds (docs/design.md PAY-10, PAY-11, PAY-16, W-15, W-16), on a desktop and
// at 360 pixels: the Disputes page, with the open ones as it opens and every one on its chip, the
// payments list, and the stuck charges and stuck refunds it leads to, each passing the accessibility check. A refund through the payment company in its two
// steps, a payment awaiting the treasurer's decision, a dispute and a charge settled by hand each need a
// payment the fake payment plugin took, which the stage's fixtures cannot make yet: those specs are
// marked to be written once a fixture makes one, and the frontend's own tests hold each page meanwhile.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuOffers, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/disputes' };

for (const width of [null, NARROWEST]) {
    test(`the disputes, the payments and what is stuck are listed${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        if (width === null) {
            await menuOffers(page, 'Disputes');
        }
        await expect(page.getByTestId('disputes')).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        await page.getByTestId('disputeChips').getByRole('link', { name: 'All disputes' }).click();
        await expect(page).toHaveURL(/\/admin\/disputes\?show=all$/);
        await expect(page.getByTestId('disputes')).toBeVisible();

        await openPage(page, '/admin/payments');
        await expect(page.getByTestId('payments')).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('stuckChargesLink').click();
        await expect(page).toHaveURL(/\/admin\/charges\/stuck$/);
        await expect(page.getByTestId('stuckCharges')).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await openPage(page, '/admin/payments');
        await page.getByTestId('stuckRefundsLink').click();
        await expect(page).toHaveURL(/\/admin\/refundOrders\/stuck$/);
        await expect(page.getByTestId('stuckRefunds')).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
    });
}

test.fixme('a refund through the payment company is ordered, moves nothing, and goes back once confirmed', async () => {
    // Needs a fixture that makes a payment the fake payment plugin took.
});

test.fixme('a payment awaiting a decision is kept as credit, and a stuck charge is settled by hand', async () => {
    // Needs a fixture that makes a payment that could not be applied, and a charge sent with no answer.
});
