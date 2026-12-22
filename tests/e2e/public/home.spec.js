// The public area, on a desktop: the visitor's home, with its month, each passing axe, not scrolling
// sideways, carrying the policy, setting one cookie and logging nothing (docs/design.md D168). Then what
// a visitor sees: the organization's name, the calendar at the home's centre, as the server lists it, the
// card that leads members in, the way in and the menu along the top; and a filter that matches nothing.
// The menu as a sheet on a phone, and the calendar's chips there, are phone/.

import { runFixture } from '../helpers/fixtures.js';
import { chipLink, openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

smokeTest('the public home page passes the accessibility check, does not scroll sideways, carries the policy, sets one cookie and logs nothing', '/');

smokeTest('the public home\'s month passes the accessibility check, does not scroll sideways, carries the policy, sets one cookie and logs nothing', '/?view=month');

test('a visitor sees the organization\'s name, the calendar, the members\' card and the way in', async ({ page }) => {
    await openPage(page, '/');

    const name = await page.getByTestId('organizationName').innerText();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    const calendar = page.getByTestId('calendar');
    await expect(calendar.getByRole('heading', { name: 'Upcoming' })).toBeVisible();
    await expect(page.getByTestId('membersCard')).toContainText('Members take classes at the member price.');
    await expect(page.getByTestId('signInLink')).toBeVisible();
    await expect(page.getByTestId('publicNavigation').getByRole('link', { name: 'Home', exact: true })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Show the menu' })).toBeHidden();

    await page.getByTestId('signInLink').click();
    await expect(page.getByTestId('signInForm')).toBeVisible();
});

test('a filter that matches nothing says so and offers everything again', async ({ page, request }) => {
    const empty = await runFixture(request, 'publicCalendarScreens', 'categoryWithNothing');
    await openPage(page, '/');

    await (await chipLink(page.getByTestId('calendar'), empty.name)).click();
    await expect(page.getByTestId('calendarEmpty')).toHaveText(/No results\./);
    await page.getByRole('link', { name: 'Show everything' }).click();
    await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/);
});
