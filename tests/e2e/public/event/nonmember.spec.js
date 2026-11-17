// A visitor registers for a class without signing in, on the nonmember's side of its panel (docs/design.md
// EVT-4, EVT-6, D214, D243), on the events the publicEventScreens fixture makes. The side is headed "Not a
// member? Register here" and never says guest; it asks a name and an email, and who is coming where
// children may come, with a row for each child. Pressing it holds the seat, and the panel says until
// when; letting the seat go draws the form again. A press with nothing typed comes back in the server's
// words. Each is done at 360 pixels and on a wide screen, over the calendar in the panel's window, and
// with script off on the event's own page. Paying for the seat is nonmemberPay.spec.js.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

/** A wide screen, in CSS pixels. */
const WIDE = 1440;

/**
 * The events made for one test.
 *
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<Record<string, { publicId: string }>>} The events, by state.
 */
async function makeEvents(request) {
    return runFixture(request, 'publicEventScreens', 'events');
}

/**
 * An event's own path.
 *
 * @param {{ publicId: string }} event The event.
 * @returns {string} Its path.
 */
function pathOf(event) {
    return `/events/${event.publicId}`;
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
 * Fill the nonmember's form with a name and an address, and press it.
 *
 * @param {import('@playwright/test').Locator} side The nonmember's side.
 */
async function holdASeat(side) {
    await side.getByLabel('Your name').fill('Sample Visitor');
    await side.getByLabel('Email address').fill(ownAddress());
    await side.getByTestId('eventPurchaseButton').click();
}

for (const [name, width] of [['at 360 pixels', NARROWEST], ['on a wide screen', WIDE]]) {
    test.describe(name, () => {
        test.use({ viewport: { width, height: 900 } });

        test('a visitor holds a seat, is told until when, and lets it go', async ({ page, request }) => {
            const events = await makeEvents(request);
            await openPage(page, pathOf(events.twoPriceClass));
            const side = page.getByTestId('eventRegisterNonmember');
            await expect(side.getByRole('heading', { name: 'Not a member? Register here', level: 2 })).toBeVisible();
            await expect(side).not.toContainText(/guest/i);

            await holdASeat(side);

            await expect(side.getByRole('heading', { name: 'Your seat is held', level: 2 })).toBeVisible();
            await expect(side).toContainText(/Until \d{1,2}:\d{2} [ap]m\. After that it is released for someone else\./);
            await expect(side.getByTestId('eventPurchaseAddressShown')).toContainText('We will send your confirmation to');
            await expect(side.getByTestId('eventPurchasePayButton')).toHaveText('Pay $35.00');
            await checkAccessibility(page);
            await checkNoSidewaysScroll(page);

            await side.getByTestId('eventPurchaseLetGoButton').click();
            await expect(side.getByTestId('eventNonmemberDone')).toHaveText('Your seat was released.');
            await expect(side.getByTestId('eventPurchaseButton')).toBeVisible();
        });

        test('a press with nothing typed comes back in the server\'s words with the field marked', async ({ page, request }) => {
            const events = await makeEvents(request);
            await openPage(page, pathOf(events.twoPriceClass));
            const side = page.getByTestId('eventRegisterNonmember');

            await side.getByLabel('Email address').fill(ownAddress());
            await side.getByTestId('eventPurchaseButton').click();

            await expect(side.getByTestId('eventNonmemberRefused')).toBeVisible();
            await expect(side.getByLabel('Your name')).toHaveAttribute('aria-invalid', 'true');
            await checkAccessibility(page);
        });
    });
}

test('a parent adds a row for a second child, with what was typed kept', async ({ page, request }) => {
    const events = await makeEvents(request);
    await openPage(page, pathOf(events.twoPriceClass));
    const side = page.getByTestId('eventRegisterNonmember');

    await side.getByLabel('Your name').fill('Sample Parent');
    await side.getByText('Me and my children', { exact: true }).click();
    await expect(side.getByTestId('eventChildren')).toBeVisible();
    await side.getByLabel('Child\'s name').fill('Sample Child');
    await side.getByTestId('eventAddChild').click();

    await expect(side.getByTestId('eventChild')).toHaveCount(2);
    await expect(side.getByLabel('Your name')).toHaveValue('Sample Parent');
    await expect(side.getByLabel('Child 1: name')).toHaveValue('Sample Child');
});

test('over the calendar every step stays in the panel\'s window', async ({ page, request }) => {
    const events = await makeEvents(request);
    await openPage(page, '/');
    await page.locator(`a[href$="${pathOf(events.twoPriceClass)}"]`).first().click();
    const modal = page.locator('dialog.mh-modal');
    const side = modal.getByTestId('eventRegisterNonmember');
    await expect(side).toBeVisible();

    await holdASeat(side);

    await expect(modal.getByRole('heading', { name: 'Your seat is held', level: 2 })).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`${pathOf(events.twoPriceClass)}$`));
    await modal.getByTestId('eventPurchaseLetGoButton').click();
    await expect(modal.getByTestId('eventNonmemberDone')).toHaveText('Your seat was released.');
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the event\'s own page holds the seat and lets it go, with every field shown', async ({ page, request }) => {
        const events = await makeEvents(request);
        await page.goto(pathOf(events.twoPriceClass));
        const side = page.getByTestId('eventRegisterNonmember');
        await expect(side.getByTestId('eventChildren')).toBeVisible();

        await holdASeat(side);

        await expect(page).toHaveURL(new RegExp(`${pathOf(events.twoPriceClass)}$`));
        await expect(side.getByRole('heading', { name: 'Your seat is held', level: 2 })).toBeVisible();
        await side.getByTestId('eventPurchaseLetGoButton').click();
        await expect(side.getByTestId('eventPurchaseButton')).toBeVisible();
    });
});
