// The calendar a visitor sees, on a desktop and on a phone 360 pixels wide (docs/design.md EVT-2, EVT-28):
// the visitor's home and the events page drawn from the server's real list, on a calendar shaped like
// what the organization runs, which the publicCalendarScreens fixture makes from tomorrow on. The open
// night and the public meetup read as things to just come to, the class for everyone shows both prices,
// and nothing for members and no private booking is on any page. Each card is one link, marked to open
// the event's page in the modal, and its one button reads Details. The chips are links passed to the
// server, with script on and off. On a wide screen the month stands beside the list; on a phone it is not
// drawn. Each page passes the accessibility check at its width and at 360 pixels.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

/** The width from which the month stands beside the list, in CSS pixels (62rem). */
const WIDE = 992;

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

test('a visitor\'s home shows what anyone can just come to and the classes with both prices, and nothing for members', async ({ page, request }) => {
    const made = await makeCalendar(request);

    await openPage(page, '/');

    const openNight = card(page, made.openNights[0]);
    await expect(openNight).toContainText('Drop-in');
    await expect(openNight).toContainText('No sign-up needed');
    await expect(openNight).toContainText('Free');
    await expect(openNight).toHaveAttribute('data-mh-modal', '');
    await expect(card(page, made.meetups[0])).toContainText('No sign-up needed');
    const priced = card(page, made.twoPriceClass);
    await expect(priced).toContainText('$35.00');
    await expect(priced).toContainText('members $20.00');
    await expect(priced).toContainText('seats left');
    await expect(card(page, made.fourMeetings)).toContainText(/Class · 4 \w+days/);
    await expect(card(page, made.canceledNight)).toContainText('Canceled');
    await expect(card(page, made.fairElsewhere)).toContainText('Sign-up is elsewhere');
    for (const hidden of [made.membersClass, made.pricedMembersClass, made.membersSocial, made.privateBooking, ...made.workDays]) {
        await expect(card(page, hidden)).toHaveCount(0);
    }
    const buttons = page.getByTestId('calendar').locator('a[data-mh-modal] .btn');
    await expect(buttons.filter({ hasNotText: 'Details' })).toHaveCount(0);
    await expect(page.getByTestId('calendar').getByText('Register', { exact: true })).toHaveCount(0);
    await expect(page.getByTestId('membersCard')).toContainText('Members take classes at the member price.');
    await expect(page.getByTestId('calendarMore')).toContainText(/^Show \w+$/);
});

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

test('on a wide screen the month stands beside the list and marks the days, and on a phone it is not drawn', async ({ page, request }) => {
    await makeCalendar(request);
    await openPage(page, '/');

    const month = page.getByTestId('calendar').getByRole('group');
    if ((page.viewportSize()?.width ?? 0) >= WIDE) {
        await expect(month).toBeVisible();
        const list = await page.getByTestId('calendar').getByRole('heading', { name: 'Coming up' }).boundingBox();
        const beside = await month.boundingBox();
        expect(beside.x, 'the month is to the right of the list').toBeGreaterThan(list.x + list.width);
        await expect(month.locator('a[href^="#calendar-day-"]').first()).toBeVisible();
    } else {
        await expect(month).toBeHidden();
    }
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
