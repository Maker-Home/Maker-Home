// An invoice's, a person's account's and an order to pay credit out's pages under the record head
// (docs/design.md ADM-1, PAY-5, PAY-19, PAY-41; docs/codingStandards.md, Pages, "A record's page"), tried
// as the admin who keeps the money, pressing nothing that charges, records or pays out:
//  1. an invoice opened from the list steps through it; the head draws no Save, links to the sections
//     Invoice and Payments, holds Record a payment where Save would, and More holds the charge of the saved
//     card, whose box is opened and closed with Cancel;
//  2. the payer's account draws Back alone to the person, by name, no Save, Create an invoice in More;
//  3. an order to pay credit out opened from the account steps through the person's orders, and Back leads
//     to the account.
// The frontend's own tests hold what each press sends (tests/Feature/Admin/Money/InvoiceAccountPagesTest.php).

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/invoices' };

for (const width of [null, NARROWEST]) {
    test(`an invoice opened from the list steps through it, with Record a payment in the head and the charge in More${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await runFixture(request, 'ledger', 'invoice', { amounts: [1500] });
        await runFixture(request, 'ledger', 'invoice', { amounts: [2500] });
        await signInAsAdmin(page, request, AS_ADMIN);

        await page.getByTestId('invoiceLink').first().click();
        await expect(page).toHaveURL(/\/admin\/invoices\/[A-Za-z0-9]{22,64}\?from=%2Fadmin%2Finvoices/);
        await expect(page.getByTestId('place')).toHaveText(/^1 of \d+/);
        await expect(page.getByTestId('save')).toHaveCount(0);
        await expect(page.getByTestId('sectionLinks').getByRole('link')).toHaveText(['Invoice', 'Payments']);
        await expect(page.getByTestId('recordHead').getByTestId('recordPayment')).toBeVisible();
        await page.getByTestId('more').locator(':scope > summary').click();
        await page.getByTestId('chargeForm').locator('summary').click();
        const modal = page.getByTestId('modalDialog');
        await expect(modal.getByRole('heading', { name: /^(Charge \$|Pay this invoice with )/ })).toBeVisible();
        await modal.getByRole('button', { name: 'Cancel' }).click();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('next').click();
        await expect(page.getByTestId('place')).toHaveText(/^2 of \d+/);
        await page.getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/invoices$/);
    });
}

test('a person\'s account goes back to the person, and an order paid out from it steps through their orders', async ({ page, request }) => {
    const invoice = await runFixture(request, 'ledger', 'invoice', { amounts: [1500] });
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, `/admin/invoices/${invoice.publicId}`);
    await page.getByTestId('payer').click();
    const person = new URL(page.url()).pathname;
    await openPage(page, `${person}/account`);

    await expect(page.getByTestId('back')).toHaveAttribute('href', new RegExp(`${person}$`));
    await expect(page.getByTestId('back')).toHaveAttribute('title', /^Back to /);
    await expect(page.getByTestId('place')).toHaveCount(0);
    await expect(page.getByTestId('save')).toHaveCount(0);
    await page.getByTestId('more').locator(':scope > summary').click();
    await expect(page.getByTestId('raiseInvoice')).toBeVisible();
    await page.getByTestId('more').locator(':scope > summary').click();
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    const order = page.getByTestId('payoutLink').first();
    test.skip(await order.count() === 0, 'The account lists no payout.');
    await order.click();
    await expect(page).toHaveURL(/\/admin\/creditPayouts\/[A-Za-z0-9]{22,64}\?from=%2Fadmin%2Fpeople%2F/);
    await expect(page.getByTestId('place')).toHaveText(/^1 of \d+/);
    await expect(page.getByTestId('save')).toHaveCount(0);
    await page.getByTestId('back').click();
    await expect(page).toHaveURL(/\/admin\/people\/[A-Za-z0-9]{22,64}\/account$/);
});
