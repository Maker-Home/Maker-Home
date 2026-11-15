// The public area, on a desktop and on a phone 360 pixels wide: the visitor's home, the calendar page and
// the component page in the public layout. With the portal's and the admin's, the acceptance of the kit
// (docs/design.md D168): each page passes axe, fits 360 pixels, carries the policy, sets one cookie and
// logs nothing. Then what a visitor sees: the organization's name, the calendar at the home's centre,
// as the server lists it (public/calendar/ holds what it draws), the card that leads members in, and the
// way in; the menu,
// along the top of a wide screen and a sheet under the header on a phone, with script on and off.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

/** The width from which the menu stands along the top, in CSS pixels (62rem). */
const WIDE = 992;

smokeTest('the public home page passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/');

smokeTest('the calendar page passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/events');

smokeTest('the calendar page\'s month passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/events?view=month');

smokeTest('the component page in the public layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components');

/**
 * Whether the page is drawn at a wide screen's width, where the menu stands along the top.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {boolean} Whether it is wide.
 */
function isWide(page) {
    return (page.viewportSize()?.width ?? 0) >= WIDE;
}

/**
 * See the calendar entry of the public menu, opening the phone's sheet first where there is one, and
 * close the sheet again.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectTheMenu(page) {
    const menu = page.getByTestId('publicNavigation');
    if (isWide(page)) {
        await expect(menu.getByRole('link', { name: 'Classes and events' })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Show the menu' })).toBeHidden();
        return;
    }
    await expect(menu).toBeHidden();
    await page.getByRole('link', { name: 'Show the menu' }).click();
    await expect(menu.getByRole('link', { name: 'Classes and events' })).toBeVisible();
    await page.getByRole('link', { name: 'Hide the menu' }).click();
    await expect(menu).toBeHidden();
}

test('a visitor sees the organization\'s name, the calendar, the members\' card and the way in', async ({ page }) => {
    await openPage(page, '/');

    const name = await page.getByTestId('organizationName').innerText();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    const calendar = page.getByTestId('calendar');
    await expect(calendar.getByRole('heading', { name: 'Coming up' })).toBeVisible();
    await expect(page.getByTestId('membersCard')).toContainText('Members take classes at the member price.');
    await expect(page.getByTestId('signInLink')).toBeVisible();
    await expectTheMenu(page);

    await page.getByTestId('signInLink').click();
    await expect(page.getByTestId('signInForm')).toBeVisible();
});

test('a filter that matches nothing says so and offers everything again', async ({ page, request }) => {
    const empty = await runFixture(request, 'publicCalendarScreens', 'categoryWithNothing');
    await openPage(page, '/events');

    await page.getByTestId('calendar').getByRole('link', { name: empty.name, exact: true }).click();
    await expect(page.getByTestId('calendarEmpty')).toHaveText(/Nothing matches\./);
    await page.getByRole('link', { name: 'Show everything' }).click();
    await expect(page).toHaveURL(/\/events$/);
});

test('the calendar page offers its three views on a wide screen, and its sign-in comes back to it', async ({ page }) => {
    await openPage(page, '/events');

    await expect(page.getByTestId('publicNavigation').getByRole('link', { name: 'Classes and events' })).toHaveAttribute('aria-current', 'page');
    for (const view of ['Month', 'Week', 'List']) {
        if (!isWide(page)) {
            // A phone shows the calendar's title alone, as the approved sketch does.
            await expect(page.getByRole('link', { name: view, exact: true })).toBeHidden();
            continue;
        }
        await page.getByRole('link', { name: view, exact: true }).click();
        await expect(page.getByRole('link', { name: view, exact: true })).toHaveAttribute('aria-current', 'true');
        await expect(page.getByTestId('calendar')).toHaveClass(new RegExp(`mh-calendar--${view.toLowerCase()}`));
    }
    await expect(page.getByTestId('signInLink')).toHaveAttribute('href', /\/signIn\?returnTo=%2Fevents$/);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the menu still opens on a phone and the calendar still filters', async ({ page }) => {
        await page.goto('/');
        await expectTheMenu(page);

        await page.goto('/events');
        await page.getByRole('link', { name: 'Free', exact: true }).click();
        await expect(page).toHaveURL(/\/events\?show=free$/);
        await expect(page.getByTestId('calendar').getByRole('link', { name: 'Free', exact: true })).toHaveAttribute('aria-current', 'true');
    });
});
