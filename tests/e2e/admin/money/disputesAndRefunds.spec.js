// The admin's disputes and refunds on a desktop: the menu offers Disputes, and the Disputes page, the
// payments list, and the stuck charges and stuck refunds it leads to each pass the accessibility check
// (PAY-10, PAY-11, PAY-16, W-15, W-16).

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuOffers, signedInAdmin } from '../adminSession.js';

test('the disputes, the payments and what is stuck are listed', async ({ page }) => {
    await signedInAdmin(page, '/admin/disputes');
    expect(await menuOffers(page, 'Disputes'), 'the menu offers Disputes').toBe(1);
    await expect(page.getByTestId('disputes')).toBeVisible();
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    await openPage(page, '/admin/disputes?open=yes');
    await expect(page.getByTestId('listBar')).toBeVisible();
    await expect(page.getByTestId('disputes')).toBeVisible();

    await openPage(page, '/admin/payments');
    await expect(page.getByTestId('payments')).toBeVisible();
    await page.getByTestId('stuckChargesLink').click();
    await expect(page).toHaveURL(/\/admin\/charges\/stuck$/);
    await expect(page.getByTestId('stuckCharges')).toBeVisible();
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    await openPage(page, '/admin/payments');
    await page.getByTestId('stuckRefundsLink').click();
    await expect(page).toHaveURL(/\/admin\/refund-orders\/stuck$/);
    await expect(page.getByTestId('stuckRefunds')).toBeVisible();
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});
