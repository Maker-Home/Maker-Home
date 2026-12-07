// The pay link in a message about a failed payment (docs/design.md PAY-24, SEC-32, D130; decision 57 of
// the phase 2 plan), on a case the memberPaymentsScreens fixture opens with its link: opening the link
// changes nothing and leaves an address with no secret; the page shows what is owed; one press pays it in
// the development plugin's fields, the card becomes the saved one, and the Billing page, which reads the
// server, shows nothing left to pay. An old link says so plainly.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

test('opening the link changes nothing, and the press pays and saves the card', async ({ page, request }) => {
    const made = await runFixture(request, 'memberPaymentsScreens', 'payLink', { password: PASSWORD });
    const link = new URL(made.payLink, stage.frontendUrl);
    const landed = link.toString();

    const answer = await page.goto(landed);
    expect(answer?.status()).toBe(200);
    expect(page.url()).not.toContain(link.searchParams.get('link'));
    await expect(page.getByTestId('payLinkPay')).toBeVisible();
    await openPage(page, new URL(page.url()).pathname);

    await page.getByTestId('payLinkPay').click();
    await expect(page.getByLabel('Test outcome')).toBeVisible();
    await page.getByLabel('Test outcome').selectOption('succeeded');
    await page.getByTestId('checkoutPay').click();
    await expect(page.getByTestId('checkoutSucceeded')).toContainText('Paid. Thank you.');

    await signIn(page, made, '/portal/payments');
    await expect(page.getByTestId('paymentsNothingToPay')).toBeVisible();
    await expect(page.getByTestId('paymentsMethodHints')).toBeVisible();
});

test('a link that does not work says so plainly', async ({ page }) => {
    await page.goto('/pay?link=aSecretThatNamesNoLinkAtAllOfAnyKnownLength0123456');

    await expect(page.getByTestId('payLinkNotWorking')).toBeVisible();
    expect(new URL(page.url()).pathname).toBe('/pay/notWorking');
});
