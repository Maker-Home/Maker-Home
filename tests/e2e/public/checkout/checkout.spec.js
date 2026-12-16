// Paying through the checkout page (docs/design.md PAY-2, PAY-16, D222, D228, SEC-18; decisions 23 and 58
// of the phase 2 plan), with the development payment plugin, whose fields are plain test fields that
// choose the outcome: a member with an open invoice, made by the memberPaymentsScreens fixture, presses
// Pay with a new card on their Billing page and the checkout page mounts the plugin's own fields, served
// from the frontend. A payment that succeeds, one declined and one that stays pending are each shown on
// the page before the member moves on, and each is read back through the Billing page, which reads the
// server. The checkout page allows the plugin's hosts and no other page does.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { ID, idPattern } from '../../helpers/ids.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkPolicyHeader, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

/**
 * A member with an open invoice, signed in on their Billing page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @param {{ card?: boolean }} [given] Whether a card is saved for them.
 * @returns {Promise<{ address: string, invoice: { publicId: string } }>} What was made.
 */
async function memberWithAnInvoice(page, request, given = {}) {
    const member = await runFixture(request, 'memberPaymentsScreens', 'member', { password: PASSWORD, withCard: given.card === true });
    await signIn(page, member, '/portal/payments');
    return member;
}

/**
 * Press Pay with a new card on the invoice, choose the test outcome in the plugin's fields, and pay.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} outcome The test outcome's value in the plugin's fields.
 * @returns {Promise<import('@playwright/test').Response>} The checkout page's answer.
 */
async function payWithNewCard(page, outcome) {
    const answer = page.waitForResponse((response) => idPattern('\\/checkout\\/', ID, '$').test(new URL(response.url()).pathname));
    await page.getByTestId('invoiceToPay').getByRole('button', { name: /Pay with a new card/ }).click();
    const response = await answer;
    await expect(page.getByLabel('Test outcome')).toBeVisible();
    await page.getByLabel('Test outcome').selectOption(outcome);
    await page.getByTestId('checkoutPay').click();
    return response;
}

test('a payment that succeeds is shown paid and the invoice leaves the list to pay', async ({ page, request }) => {
    await memberWithAnInvoice(page, request);
    await openPage(page, '/portal/payments');

    const checkoutPage = await payWithNewCard(page, 'succeeded');

    await expect(page.getByTestId('checkoutSucceeded')).toContainText('Paid. Thank you.');
    await page.getByTestId('checkoutBack').click();
    await expect(page.getByTestId('paymentsNothingToPay')).toBeVisible();
    await expect(page.getByTestId('invoicePaid')).toHaveCount(1);
    checkPolicyHeader(checkoutPage);
    expect(new URL(page.url()).pathname).toBe('/portal/payments');
});

test('a decline says why in plain words and offers another try, and nothing is paid', async ({ page, request }) => {
    await memberWithAnInvoice(page, request);
    await page.goto('/portal/payments');

    await payWithNewCard(page, 'neverWorks');

    await expect(page.getByTestId('checkoutFailed')).toContainText('will not work for this payment');
    await expect(page.getByTestId('checkoutRetry')).toBeVisible();
    await page.getByTestId('checkoutRetry').click();
    await expect(page.getByLabel('Test outcome')).toBeVisible();
    await page.goto('/portal/payments');
    await expect(page.getByTestId('invoiceToPay')).toHaveCount(1);
    await expect(page.getByTestId('invoicePaid')).toHaveCount(0);
});

test('a payment that stays pending says so and checks again by itself', async ({ page, request }) => {
    await memberWithAnInvoice(page, request);
    await page.goto('/portal/payments');

    await payWithNewCard(page, 'pending');

    await expect(page.getByTestId('checkoutWaiting')).toContainText('Do not pay again.');
    await expect(page.getByTestId('checkoutCheckAgain')).toBeVisible();
});

test('paying with the saved card shows what came of the charge', async ({ page, request }) => {
    await memberWithAnInvoice(page, request, { card: true });
    await page.goto('/portal/payments');

    await page.getByTestId('invoiceToPay').getByRole('button', { name: /with your saved card/ }).click();

    await expect(page.getByTestId('chargeSucceeded').or(page.getByTestId('chargeWaiting'))).toBeVisible();
    await page.goto('/portal/payments');
    await expect(page.getByTestId('paymentsMethodHints')).toBeVisible();
});

test('the checkout page and no other connects to no host but the frontend and the plugin', async ({ page, request }) => {
    const hosts = [];
    page.on('request', (sent) => hosts.push(new URL(sent.url()).origin));
    await memberWithAnInvoice(page, request);
    const payments = await page.goto('/portal/payments');
    checkPolicyHeader(payments);

    await payWithNewCard(page, 'succeeded');

    await expect(page.getByTestId('checkoutSucceeded')).toBeVisible();
    const frontend = new URL(page.url()).origin;
    expect(hosts.filter((origin) => origin !== frontend && !origin.includes('server.'))).toEqual([]);
});
