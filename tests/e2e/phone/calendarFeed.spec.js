// The line "Add to your calendar" under the visitor's calendar, on a phone: a link to the public calendar
// feed, of every published event with no chip on and of one category once its chip is chosen (EVT-14).

import { runFixture } from '../helpers/fixtures.js';
import { chipLink, openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

test('a visitor who chooses a category gets the feed of that category', async ({ page, request }) => {
    const made = await runFixture(request, 'publicCalendarScreens', 'calendar');
    await openPage(page, '/');

    const line = page.getByTestId('calendarFeedLine').getByRole('link', { name: 'Add to your calendar', exact: true });
    await expect(line).toHaveAttribute('href', /\/calendarFeed$/);

    await (await chipLink(page.getByTestId('calendar'), made.category.name)).click();

    await expect(page).toHaveURL(new RegExp(`category=${made.category.id}`));
    await expect(line).toHaveAttribute('href', new RegExp(`/calendarFeed\\?categoryId=${made.category.id}$`));
});
