// A visitor registers for a class without signing in, on the nonmember's side of its panel (docs/design.md
// EVT-4, EVT-6, D214, D243, D287), on the sessions the publicSessionScreens fixture makes. The side is headed
// "Not a member? Register here" and never says guest; it asks a name and the email address twice, which
// must match, and offers "Add a
// child", which draws a child's fields with "Remove" and "+ Add child". Pressing "Continue to
// payment" holds the seat and lands on the checkout page; coming back unpaid, the panel says the seat is
// held, until when, with Pay; letting the seat go draws the form again. A press with nothing typed comes
// back in the server's words. Each is done at 360 pixels and on a wide screen, from a line of the calendar,
// and with script off on the session's own page. Paying for the seat is nonmemberPay.spec.js.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { ID, idPattern } from '../../helpers/ids.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

/** A wide screen, in CSS pixels. */
const WIDE = 1440;

/**
 * The sessions made for one test.
 *
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<Record<string, { publicId: string }>>} The sessions, by state.
 */
async function makeEvents(request) {
    return runFixture(request, 'publicSessionScreens', 'events');
}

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
 * An email address of this test's own, so that no two runs share one.
 *
 * @returns {string} The address.
 */
function ownAddress() {
    return `visitor.${Date.now()}.${Math.floor(Math.random() * 1e6)}@example.org`;
}

/**
 * Type an email address in both of the nonmember's email fields, the second by pasting it as a person may.
 *
 * @param {import('@playwright/test').Locator} side The nonmember's side.
 * @param {string} address The address.
 * @param {string} [again] What the second field is given; the same address where left out.
 */
async function typeAddress(side, address, again = address) {
    await side.getByLabel('Email', { exact: true }).fill(address);
    await side.getByLabel('Confirm email', { exact: true }).fill(again);
}

/**
 * Fill the nonmember's form with a name and an address, press it, and land on the checkout page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').Locator} side The nonmember's side.
 */
async function holdASeat(page, side) {
    await side.getByLabel('Your name').fill('Sample Visitor');
    await typeAddress(side, ownAddress());
    await side.getByTestId('eventPurchaseButton').click();
    await expect(page).toHaveURL(idPattern('\\/checkout\\/', ID, '$'));
}

for (const [name, width] of [['at 360 pixels', NARROWEST], ['on a wide screen', WIDE]]) {
    test.describe(name, () => {
        test.use({ viewport: { width, height: 900 } });

        test('a visitor goes straight to payment, comes back unpaid to the seat held with Pay, and lets it go', async ({ page, request }) => {
            const events = await makeEvents(request);
            await openPage(page, pathOf(events.twoPriceClass));
            const side = page.getByTestId('eventRegisterNonmember');
            await expect(side.getByRole('heading', { name: 'Not a member? Register here', level: 2 })).toBeVisible();
            await expect(side).not.toContainText(/guest/i);
            await expect(side).not.toContainText(/emergency/i);
            await expect(side.getByLabel('Child\'s name')).toHaveCount(0);

            await holdASeat(page, side);
            await openPage(page, pathOf(events.twoPriceClass));

            await expect(side.getByRole('heading', { name: 'Your seat is held', level: 2 })).toBeVisible();
            await expect(side).toContainText(/Until \d{1,2}:\d{2} [ap]m\. After that it is released for someone else\./);
            await expect(side.getByTestId('eventPurchaseAddressShown')).toContainText('We will send your confirmation to');
            await expect(side.getByTestId('eventPurchasePayButton')).toHaveText('Pay $50.00');
            await checkAccessibility(page);
            await checkNoSidewaysScroll(page);

            await side.getByTestId('eventPurchaseLetGoButton').click();
            await expect(side.getByTestId('eventPurchaseButton')).toBeVisible();
        });

        test('a press with nothing typed comes back in the server\'s words with the field marked', async ({ page, request }) => {
            const events = await makeEvents(request);
            await openPage(page, pathOf(events.twoPriceClass));
            const side = page.getByTestId('eventRegisterNonmember');

            await typeAddress(side, ownAddress());
            await side.getByTestId('eventPurchaseButton').click();

            await expect(side.getByTestId('eventNonmemberRefused')).toBeVisible();
            await expect(side.getByLabel('Your name')).toHaveAttribute('aria-invalid', 'true');
            await checkAccessibility(page);
        });

        test('two email addresses that differ are refused in place, and nothing is held', async ({ page, request }) => {
            const events = await makeEvents(request);
            await openPage(page, pathOf(events.twoPriceClass));
            const side = page.getByTestId('eventRegisterNonmember');

            await side.getByLabel('Your name').fill('Sample Visitor');
            await typeAddress(side, 'visitor@example.org', 'visiter@example.org');
            await side.getByTestId('eventPurchaseButton').click();

            await expect(page).toHaveURL(new RegExp(`${pathOf(events.twoPriceClass)}/[a-z0-9-]+$`));
            await expect(side.getByTestId('eventNonmemberRefused')).toContainText('The two email addresses do not match.');
            await expect(side.getByLabel('Confirm email', { exact: true })).toHaveAttribute('aria-invalid', 'true');
            await expect(side.getByTestId('eventPurchaseButton')).toBeVisible();
            await checkAccessibility(page);
        });
    });
}

test('a parent adds a child, then a second, and removes one, with what was typed kept', async ({ page, request }) => {
    const events = await makeEvents(request);
    await openPage(page, pathOf(events.twoPriceClass));
    const side = page.getByTestId('eventRegisterNonmember');
    await expect(side.getByTestId('eventChildren')).toHaveCount(0);

    await side.getByLabel('Your name').fill('Sample Parent');
    await side.getByTestId('eventAddChild').click();
    await expect(side.getByTestId('eventChildren')).toBeVisible();
    await expect(side.getByLabel('I am coming too')).toBeChecked();
    await expect(side.getByLabel('Your date of birth')).toBeVisible();
    await side.getByLabel('Child\'s name').fill('Sample Child');
    await side.getByRole('button', { name: '+ Add child' }).click();

    await expect(side.getByTestId('eventChild')).toHaveCount(2);
    await expect(side.getByLabel('Your name')).toHaveValue('Sample Parent');
    await expect(side.getByLabel('Child\'s name').first()).toHaveValue('Sample Child');
    await checkAccessibility(page);

    await side.getByRole('button', { name: 'Remove' }).first().click();
    await expect(side.getByTestId('eventChild')).toHaveCount(1);
    await expect(side.getByLabel('Child\'s name')).toHaveValue('');
});

test('from a line of the calendar the press goes on to the checkout page, and letting the seat go draws the form again', async ({ page, request }) => {
    const events = await makeEvents(request);
    await openPage(page, '/');
    await page.locator(`a[href*="${pathOf(events.twoPriceClass)}/"]`).first().click();
    const side = page.getByTestId('eventRegisterNonmember');
    await expect(side).toBeVisible();

    await holdASeat(page, side);

    await openPage(page, '/');
    await page.locator(`a[href*="${pathOf(events.twoPriceClass)}/"]`).first().click();
    await expect(side.getByRole('heading', { name: 'Your seat is held', level: 2 })).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`${pathOf(events.twoPriceClass)}/[a-z0-9-]+$`));
    await side.getByTestId('eventPurchaseLetGoButton').click();
    await expect(side.getByTestId('eventPurchaseButton')).toBeVisible();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the session\'s own page adds a child, goes to payment, and lets the seat go', async ({ page, request }) => {
        const events = await makeEvents(request);
        await page.goto(pathOf(events.twoPriceClass));
        const side = page.getByTestId('eventRegisterNonmember');
        await side.getByTestId('eventAddChild').click();
        await expect(side.getByTestId('eventChildren')).toBeVisible();
        await side.getByLabel('Child\'s name').fill('Sample Child');
        await side.getByRole('button', { name: '+ Add child' }).click();
        await expect(side.getByTestId('eventChild')).toHaveCount(2);
        await side.getByRole('button', { name: 'Remove' }).first().click();
        await expect(side.getByTestId('eventChild')).toHaveCount(1);
        await expect(side.getByLabel('Child\'s name')).toHaveValue('');

        await holdASeat(page, side);
        await page.goto(pathOf(events.twoPriceClass));

        await expect(side.getByRole('heading', { name: 'Your seat is held', level: 2 })).toBeVisible();
        await side.getByTestId('eventPurchaseLetGoButton').click();
        await expect(side.getByTestId('eventPurchaseButton')).toBeVisible();
    });
});
