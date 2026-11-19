// The line "Add to your calendar" under the visitor's calendar (docs/design.md EVT-14): a link to the
// public calendar feed at the address the organization's read gives. With no chip on it is the feed of
// every published event; once a visitor chooses a category's chip, the calendar is redrawn in place and
// the line's address carries that category, so a calendar program subscribes to that category alone.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

test('a visitor who chooses a category gets the feed of that category', async ({ page, request }) => {
    const made = await runFixture(request, 'publicCalendarScreens', 'calendar');
    await openPage(page, '/');

    const line = page.getByTestId('calendarFeedLine').getByRole('link', { name: 'Add to your calendar', exact: true });
    await expect(line).toHaveAttribute('href', /\/calendarFeed$/);

    await page.getByTestId('calendar').getByRole('link', { name: made.category.name, exact: true }).click();

    await expect(page).toHaveURL(new RegExp(`category=${made.category.id}`));
    await expect(line).toHaveAttribute('href', new RegExp(`/calendarFeed\\?categoryId=${made.category.id}$`));
});
