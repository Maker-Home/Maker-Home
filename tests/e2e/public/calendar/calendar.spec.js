// The calendar a visitor sees, on a desktop and on a phone 360 pixels wide (docs/design.md EVT-2, EVT-28):
// the visitor's home and the events page drawn from the server's real list, on a calendar shaped like
// what the organization runs, which the publicCalendarScreens fixture makes from tomorrow on. The chip for
// what a person can just come to lists the open nights and leaves the classes out. The chips are links
// passed to the server, with script on and off. Each page passes the accessibility check at its width and
// at 360 pixels.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

/**
 * Make the calendar through the fixture.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @returns {Promise<Record<string, any>>} What it made: each event as its type and public id.
 */
async function makeCalendar(request) {
    return runFixture(request, 'publicCalendarScreens', 'calendar');
}

/**
 * The card of one event, found by the link it is.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ publicId: string }} event The event, as the fixture answered it.
 * @returns {import('@playwright/test').Locator} Its card.
 */
function card(page, event) {
    return page.getByTestId('calendar').locator(`a[href$="/events/${event.publicId}"]`);
}

test('the chip for what a person can just come to lists the open nights and leaves the classes out', async ({ page, request }) => {
    const made = await makeCalendar(request);
    await openPage(page, '/');

    await page.getByTestId('calendar').getByRole('link', { name: 'No sign-up needed', exact: true }).click();

    await expect(page).toHaveURL(/show=noSignUp/);
    await expect(card(page, made.openNights[0])).toBeVisible();
    await expect(card(page, made.twoPriceClass)).toHaveCount(0);
    await page.getByTestId('calendar').getByRole('link', { name: made.otherCategory.name, exact: true }).click();
    await expect(card(page, made.meetups[0])).toHaveCount(0);
    await expect(card(page, made.canceledNight)).toBeVisible();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('a chip is a link and a card opens the event\'s own address', async ({ page, request }) => {
        const made = await makeCalendar(request);
        await page.goto('/');

        await page.getByTestId('calendar').getByRole('link', { name: 'Free', exact: true }).click();
        await expect(page).toHaveURL(/show=free/);
        await expect(card(page, made.openNights[0])).toBeVisible();
        await expect(card(page, made.twoPriceClass)).toHaveCount(0);
        await expect(card(page, made.openNights[0])).toHaveAttribute('href', new RegExp(`/events/${made.openNights[0].publicId}$`));
    });
});
