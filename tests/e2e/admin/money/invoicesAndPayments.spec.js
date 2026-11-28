// The admin's money screens (docs/design.md PAY-5, PAY-12, PAY-41, W-15), driven as a treasurer does, on
// a desktop and at 360 pixels: an invoice found in the list and opened with its place in it; a payment
// made outside recorded on it in the modal, through the reauthentication the API asks, paying more than
// is owed; the payment opened from the invoice, every amount read as money; the credit it left paid out
// from the person's account in two steps, the order spending nothing and the confirmation naming the
// amount and the person; and money given back outside recorded on the payment. Then a line of a second
// invoice waived, an invoice raised by hand from the account, and the payer's invoices stepped through
// from the list, back to it, filtered on the list's bar by its one Apply and opened on a built-in view.
//
// The specs share one database, so each makes its own invoices and finds them by their own ids.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, menuOffers, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/invoices' };

/** Two days ago, as a date field takes it: a day already past in the organization's time zone, wherever it is. */
const pastDay = () => new Date(Date.now() - 2 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);

for (const width of [null, NARROWEST]) {
    test(`a payment made outside is recorded, its credit paid out in two steps and money given back outside${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        const invoice = await runFixture(request, 'ledger', 'invoice', { amounts: [2500] });
        const admin = await signInAsAdmin(page, request, AS_ADMIN);
        if (width === null) {
            await menuOffers(page, 'Invoices');
            await menuOffers(page, 'Payments');
        }
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await openPage(page, `/admin/invoices/${invoice.publicId}`);
        await expect(page.getByTestId('owed')).toHaveText('$25.00');
        await checkAccessibility(page);
        await page.getByTestId('recordPayment').click();
        const modal = page.getByTestId('modalDialog');
        await expect(modal).toBeVisible();
        await modal.getByLabel('Cash').check();
        await modal.getByLabel('Amount, in USD').fill('30.00');
        await modal.getByLabel('The day it was received').fill(pastDay());
        await modal.getByRole('button', { name: 'Record the payment' }).click();
        await answerReauthentication(page, admin);
        await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('is recorded.');
        await expect(page.getByTestId('owed')).toHaveText('$0.00');
        await expect(page.getByTestId('invoiceState')).toHaveText('Paid');

        await page.getByTestId('invoicePayment').getByRole('link').click();
        await expect(page.getByTestId('amount')).toHaveText('$30.00');
        await expect(page.getByTestId('credit')).toHaveText('$5.00');
        await expect(page.getByTestId('method')).toHaveText('Cash');
        await expect(page.getByTestId('refund')).toHaveCount(0);
        // Opened from the invoice, the payment's head leads back to it alone, with no place in a list.
        await expect(page.getByTestId('back')).toHaveAttribute('href', /^\/admin\/invoices\/[A-Za-z0-9]{22,64}/);
        await expect(page.getByTestId('back')).toHaveAttribute('title', 'Back to the page you came from');
        await expect(page.getByTestId('place')).toHaveCount(0);
        await expect(page.getByTestId('save')).toHaveCount(0);
        const paymentPath = new URL(page.url()).pathname;
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('payer').click();
        await expect(page).toHaveURL(/\/admin\/people\/[A-Za-z0-9]{22,64}$/);
        await openPage(page, `${new URL(page.url()).pathname}/account`);
        await expect(page.getByTestId('inCredit')).toHaveText('$5.00');
        await page.getByTestId('payOut').click();
        await expect(modal).toBeVisible();
        await expect(modal.getByLabel('Amount, in USD')).toHaveValue('5.00');
        await modal.getByLabel('Cash').check();
        await modal.getByRole('button', { name: 'Order the payout' }).click();
        // The order's page steps through the person's orders, its way back the account it was made on.
        await expect(page).toHaveURL(/\/admin\/creditPayouts\/[A-Za-z0-9]{22,64}\?from=%2Fadmin%2Fpeople%2F/);
        await expect(page.getByTestId('save')).toHaveCount(0);
        await expect(page.getByTestId('payoutState')).toHaveText('Waiting for your confirmation');
        await expect(page.getByTestId('confirmation')).toContainText('Hand $5.00 to');
        await checkAccessibility(page);
        // Nothing is spent until the confirmation: the account still holds the credit.
        const payoutPath = new URL(page.url()).pathname;
        await page.getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/people\/[A-Za-z0-9]{22,64}\/account$/);
        await expect(page.getByTestId('inCredit')).toHaveText('$5.00');
        await openPage(page, payoutPath);
        await expect(page.getByTestId('back')).toHaveAttribute('title', 'Back to their account');
        await page.getByTestId('more').locator(':scope > summary').click();
        await page.getByTestId('confirmPayout').locator('summary').click();
        await expect(modal.getByRole('heading', { name: /^Pay \$5\.00 of credit out to / })).toBeVisible();
        await modal.getByRole('button', { name: 'Pay out $5.00' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('credit is spent by $5.00.');
        await expect(page.getByTestId('payoutState')).toHaveText('Paid out');

        await openPage(page, paymentPath);
        await page.getByTestId('more').locator(':scope > summary').click();
        await page.getByTestId('recordOutsideRefund').click();
        await expect(modal).toBeVisible();
        await modal.getByLabel('Amount refunded, in USD').fill('10.00');
        await modal.getByLabel('Refund date').fill(pastDay());
        await modal.getByLabel('Reason').fill('Handed back at the front desk.');
        await modal.getByRole('button', { name: 'Record the refund' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The refund made outside the system is recorded.');
        await expect(page.getByTestId('refunded')).toHaveText('$10.00');
        await expect(page.getByTestId('refundRow')).toContainText('Handed back at the front desk.');
    });
}

test('a line is waived, an invoice raised by hand, the list steps through what it shows, and its bar filters it', async ({ page, request }) => {
    const first = await runFixture(request, 'ledger', 'invoice', { amounts: [1500, 700] });
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const modal = page.getByTestId('modalDialog');

    await openPage(page, `/admin/invoices/${first.publicId}`);
    await page.getByTestId('adjustLine').first().click();
    await expect(modal).toBeVisible();
    await modal.getByLabel(/^Waive it/).check();
    await modal.getByLabel('Amount, in USD').fill('15.00');
    await modal.getByLabel('Reason').fill('Forgiven for helping at the open night.');
    await modal.getByRole('button', { name: 'Adjust the line' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The amount is waived.');
    await expect(page.getByTestId('owed')).toHaveText('$7.00');
    await expect(page.getByTestId('adjustment')).toContainText('Waived $15.00');

    await page.getByTestId('payer').click();
    await expect(page).toHaveURL(/\/admin\/people\/[A-Za-z0-9]{22,64}$/);
    await openPage(page, `${new URL(page.url()).pathname}/account`);
    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('raiseInvoice').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Description').first().fill('A replaced saw blade');
    await modal.getByLabel('Amount before tax, in USD').first().fill('12.00');
    await modal.getByLabel('Reason').fill('A blade broken in use.');
    await modal.getByRole('button', { name: 'Create the invoice' }).click();
    await expect(page).toHaveURL(/\/admin\/invoices\/[A-Za-z0-9]{22,64}\?from=%2Fadmin%2Fpeople%2F/);
    await expect(page.getByTestId('back')).toHaveAttribute('title', 'Back to the page you came from');
    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('is created, and');
    await expect(page.getByTestId('reason')).toHaveText('A blade broken in use.');
    await checkAccessibility(page);

    await page.getByTestId('payer').click();
    await expect(page).toHaveURL(/\/admin\/people\/[A-Za-z0-9]{22,64}$/);
    await openPage(page, `${new URL(page.url()).pathname}/account`);
    await page.getByTestId('theirInvoices').click();
    await expect(page.getByTestId('invoiceRow')).toHaveCount(2);
    await page.getByTestId('invoiceLink').first().click();
    await expect(page.getByTestId('place')).toHaveText('1 of 2');
    await page.getByTestId('next').click();
    await expect(page.getByTestId('place')).toHaveText('2 of 2');
    await expect(page.getByTestId('next')).toHaveAttribute('aria-disabled', 'true');
    await page.getByTestId('previous').click();
    await expect(page.getByTestId('place')).toHaveText('1 of 2');

    // Back returns to the list as it stood, kept to the payer, which has no pill on the bar.
    await page.getByTestId('back').click();
    await expect(page).toHaveURL(/\/admin\/invoices\?personId=[A-Za-z0-9]{22,64}$/);
    await expect(page.getByTestId('payerFilter')).toContainText('Showing the invoices of');
    await expect(page.getByTestId('pill-personId')).toHaveCount(0);
    await checkAccessibility(page);

    // Nothing set on the bar is sent until Apply, and Apply keeps the payer.
    await page.getByTestId('pill-state').locator('summary').click();
    await page.getByTestId('pill-state').getByLabel('Unpaid').check();
    await expect(page.getByTestId('pill-state').locator('summary')).toContainText('Status: Unpaid');
    await expect(page).not.toHaveURL(/state=/);
    await page.getByTestId('apply').click();
    await expect(page).toHaveURL(/\/admin\/invoices\?personId=[A-Za-z0-9]{22,64}&state=open$/);

    // A built-in view is one press from Views.
    await page.getByTestId('views').locator('summary').click();
    await page.getByTestId('views').getByRole('link', { name: 'Overdue' }).click();
    await expect(page).toHaveURL(/\/admin\/invoices\?overdue=yes&personId=[A-Za-z0-9]{22,64}&view=built-in-overdue$/);
    await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Overdue');
    await page.getByTestId('payerFilter').getByRole('link', { name: 'Show everyone\'s' }).click();
    await expect(page).toHaveURL(/\/admin\/invoices\?overdue=yes&view=built-in-overdue$/);
});
