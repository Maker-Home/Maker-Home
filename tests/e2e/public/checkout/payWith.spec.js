// Choosing the way to pay, on a phone's width: where the payment settings offer two plugins for what a
// checkout pays, the paying form draws "Pay with" with both in the settings' order, the first chosen, and the
// member who picks the second reaches that plugin's checkout (PAY-4).

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { ID, idPattern } from '../../helpers/ids.js';
import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

test.use({ viewport: { width: 390, height: 844 } });

test('on a phone a member picks the second of two ways to pay and reaches its checkout', async ({ page, request }) => {
    const member = await runFixture(request, 'memberPaymentsScreens', 'member', { password: PASSWORD, withCard: false, secondPlugin: true });
    await signIn(page, member, '/portal/payments');

    const form = page.getByTestId('invoiceToPay').getByTestId('payWithNewCardForm');
    const choice = form.getByTestId('payWith').filter({ visible: true });
    await expect(choice.getByText('Pay with')).toBeVisible();
    const ways = choice.getByRole('radio');
    await expect(ways).toHaveCount(2);
    await expect(ways.first()).toBeChecked();

    await ways.nth(1).check();
    const answer = page.waitForResponse((response) => idPattern('\\/checkout\\/', ID, '$').test(new URL(response.url()).pathname));
    await form.getByRole('button', { name: /Pay with a new card/ }).click();
    await answer;

    await expect(page.getByTestId('checkoutPay').or(page.getByTestId('checkoutGoToCompany'))).toBeVisible();
    const scrolls = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
    expect(scrolls).toBe(false);
});
