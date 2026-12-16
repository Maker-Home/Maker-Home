// Paying for a seat at a class with a card that is not saved (docs/design.md EVT-4, EVT-6, D222, R524),
// on the sessions the publicSessionScreens fixture makes. A visitor presses "Continue to payment", which holds
// the seat and lands on the checkout page with nothing between, types the card in the payment plugin's
// test fields there, where the page waits for the charge, and is sent back to the session's page, which says they are registered and what the email holds. A decline offers
// another try at the checkout page, and its way back finds the seat still held with Pay again. A member
// signed in with no saved card pays the member's price by the same path. The checkout page is a page of
// its own, and the way back opens the session.

import { PASSWORD } from '../../admin/adminSession.js';
import { ID, idPattern } from '../../helpers/ids.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

/**
 * A session's own path.
 *
 * @param {{ publicId: string }} session The session.
 * @returns {string} Its path.
 */
function pathOf(session) {
    return `/sessions/${session.publicId}`;
}

/**
 * An email address of this test's own.
 *
 * @returns {string} The address.
 */
function ownAddress() {
    return `payer.${Date.now()}.${Math.floor(Math.random() * 1e6)}@example.org`;
}

/**
 * Hold a seat as a visitor, landing on the checkout page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} path The session's path.
 */
async function holdAndGoToPay(page, path) {
    await openPage(page, path);
    const side = page.getByTestId('eventRegisterNonmember');
    await side.getByLabel('Your name').fill('Sample Visitor');
    const address = ownAddress();
    await side.getByLabel('Email', { exact: true }).fill(address);
    await side.getByLabel('Confirm email', { exact: true }).fill(address);
    await side.getByTestId('eventPurchaseButton').click();
    await expect(page).toHaveURL(idPattern('\\/checkout\\/', ID, '$'));
    await expect(page.getByLabel('Test outcome')).toBeVisible();
}

test('a visitor pays for a held seat and comes back to the session registered', async ({ page, request }) => {
    const events = await runFixture(request, 'publicSessionScreens', 'events');
    const path = pathOf(events.twoPriceClass);

    await holdAndGoToPay(page, path);
    await page.getByLabel('Test outcome').selectOption('succeeded');
    await page.getByTestId('checkoutPay').click();

    await expect(page).toHaveURL(new RegExp(`${path}/[a-z0-9-]+$`));
    const side = page.getByTestId('eventRegisterNonmember');
    await expect(side.getByRole('heading', { name: 'You are registered', level: 2 })).toBeVisible();
    await expect(side.getByTestId('eventNonmemberEmail')).toContainText('a link to manage your registration');
    await checkAccessibility(page);
});

test('a decline offers another try, and the way back finds the seat still held', async ({ page, request }) => {
    const events = await runFixture(request, 'publicSessionScreens', 'events');
    const path = pathOf(events.twoPriceClass);

    await holdAndGoToPay(page, path);
    await page.getByLabel('Test outcome').selectOption('neverWorks');
    await page.getByTestId('checkoutPay').click();
    await expect(page.getByTestId('checkoutFailed')).toBeVisible();

    await page.goto(path);
    const side = page.getByTestId('eventRegisterNonmember');
    await expect(side.getByRole('heading', { name: 'Your seat is held', level: 2 })).toBeVisible();
    await expect(side.getByTestId('eventPurchasePayButton')).toHaveText('Pay $50.00');
});

test('a member with no saved card pays the member\'s price with a card typed at the checkout', async ({ page, request }) => {
    const events = await runFixture(request, 'publicSessionScreens', 'events');
    const member = await runFixture(request, 'publicSessionScreens', 'member', { password: PASSWORD });
    const path = pathOf(events.twoPriceClass);
    await page.goto(`/sign-in?returnTo=${encodeURIComponent(path)}`);
    await page.getByTestId('signInForm').getByLabel('Email address').fill(member.address);
    await page.getByTestId('signInForm').getByLabel('Password').fill(PASSWORD);
    await page.getByTestId('signInForm').getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(new RegExp(`${path}/[a-z0-9-]+$`));

    const side = page.getByTestId('eventRegisterMember');
    await expect(side.getByTestId('eventMethod')).toContainText('Another card');
    await side.getByTestId('eventRegisterButton').click();
    await expect(page).toHaveURL(idPattern('\\/checkout\\/', ID, '$'));
    await page.getByLabel('Test outcome').selectOption('succeeded');
    await page.getByTestId('checkoutPay').click();

    await expect(page).toHaveURL(new RegExp(`${path}/[a-z0-9-]+$`));
    await expect(side.getByRole('heading', { name: 'Your registration', level: 2 })).toBeVisible();
    await openPage(page, '/portal/registrations');
    await expect(page.getByTestId('comingRegistration').first()).toContainText('Make and take class');
});
