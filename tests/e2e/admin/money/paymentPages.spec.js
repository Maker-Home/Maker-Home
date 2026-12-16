// A payment's, a refund order's and a charge's pages under the record head (docs/design.md ADM-1, PAY-5,
// PAY-10, PAY-16; docs/codingStandards.md, Pages, "A record's page"), tried as the admin who keeps the
// money, pressing nothing that charges or refunds:
//  1. a payment opened from the list of payments steps through it: the place in the list, Next leads to
//     the payment after with its place, and Back leads to the list; the head draws no Save, links to the
//     sections Payment and Refunds, and More holds Refund and Record a refund made outside;
//  2. a payment opened from the Billing tab of its payer's page goes back to that tab alone, with no place;
//  3. the stuck refunds and the stuck charges each lead to a page that steps through them, where one is
//     listed, with Settle manually in More, its modal opened and closed with Cancel.
// The frontend's own tests hold what each press sends (tests/Feature/Admin/Money/PaymentPagesTest.php).

import { checkAccessibility } from '../../helpers/accessibility.js';
import { ID, idPattern } from '../../helpers/ids.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/payments' };

for (const width of [null, NARROWEST]) {
    test(`a payment opened from the list steps through it, with its acts in More${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        const rows = page.getByTestId('paymentLink');
        test.skip(await rows.count() < 2, 'Needs two payments in the list.');

        await rows.first().click();
        await expect(page).toHaveURL(idPattern('\\/admin\\/payments\\/', ID, '\\?from=%2Fadmin%2Fpayments'));
        await expect(page.getByTestId('place')).toHaveText(/^1 of \d+/);
        await expect(page.getByTestId('save')).toHaveCount(0);
        await expect(page.getByTestId('sectionLinks').getByRole('tab')).toHaveText(['Payment', 'Refunds'], { useInnerText: true });
        await page.getByTestId('more').locator(':scope > summary').click();
        await expect(page.getByTestId('more').getByTestId('recordExternalRefund')).toBeVisible();
        await page.getByTestId('more').locator(':scope > summary').click();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('next').click();
        await expect(page.getByTestId('place')).toHaveText(/^2 of \d+/);
        await page.getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/payments$/);
    });
}

test('a payment opened from its payer\'s billing goes back to that tab alone', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const first = page.getByTestId('paymentLink').first();
    test.skip(await first.count() === 0, 'Needs a payment in the list.');
    await first.click();
    await page.getByTestId('payer').click();
    const person = new URL(page.url()).pathname;
    await openPage(page, `${person}#billing`);
    const payment = page.getByTestId('payerPayment').locator('a[href*="/admin/payments/"]').first();
    test.skip(await payment.count() === 0, 'Their billing lists no payment.');

    await payment.click();
    await expect(page.getByTestId('back')).toHaveAttribute('href', `${person}#billing`);
    await expect(page.getByTestId('back')).toHaveAttribute('title', 'Back to the page you came from');
    await expect(page.getByTestId('place')).toHaveCount(0);
    await expect(page.getByTestId('previous')).toHaveCount(0);
    await page.getByTestId('back').click();
    await expect(page).toHaveURL(new RegExp(`${person}#billing$`));
});

for (const [list, testid, settle] of [['/admin/refund-orders/stuck', 'refundOrderLink', 'settleRefund'], ['/admin/charges/stuck', 'chargeLink', 'settleCharge']]) {
    test(`a page opened from ${list} steps through it, with Settle manually in More`, async ({ page, request }) => {
        await signInAsAdmin(page, request, { ...AS_ADMIN, path: list });
        const first = page.getByTestId(testid).first();
        test.skip(await first.count() === 0, 'Nothing is stuck.');

        await first.click();
        await expect(page.getByTestId('place')).toHaveText(/^1 of \d+/);
        await expect(page.getByTestId('save')).toHaveCount(0);
        await expect(page.getByTestId('sectionLinks')).toHaveCount(0);
        await page.getByTestId('more').locator(':scope > summary').click();
        await page.getByTestId(settle).click();
        const modal = page.getByTestId('modalDialog');
        await expect(modal).toBeVisible();
        await modal.getByRole('link', { name: 'Cancel' }).click();
        await expect(modal).toBeHidden();
        await page.getByTestId('back').click();
        await expect(page).toHaveURL(new RegExp(`${list}$`));
    });
}
