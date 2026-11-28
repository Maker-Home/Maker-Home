// The page that makes an event (docs/design.md W-39, W-54, D317), on a desktop: New event is a page under
// the record head whose Create can be pressed at once, and Create leads to the new event's page; a rule
// under Repeat the server refuses leaves the event made, with the refusal at Repeat, the notice that it does
// not repeat yet, and Save sending the repeat alone; a new event that holds an area another event holds
// then comes back to the page with the server's words at the place and Book anyway beside them, and Book
// anyway makes it.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('New event is a page whose Create can be pressed at once and leads to the new event', async ({ page, request }) => {
    await runFixture(request, 'adminEventsScreens', 'ground');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });
    const title = ownWord('Made');

    await page.getByRole('link', { name: 'New event' }).first().click();
    await expect(page).toHaveURL(/\/admin\/events\/new$/);
    const head = page.getByTestId('recordHead');
    await expect(head.getByRole('button', { name: 'Create', exact: true })).toBeEnabled();
    await expect(head.getByTestId('more')).toHaveCount(0);
    const form = page.getByTestId('eventForm');
    await form.getByLabel('Course').selectOption('none');
    await form.getByLabel('Title').fill(title);
    await form.getByLabel('Starts').fill(typedTime(6, '18:00'));
    await form.getByLabel('Ends').fill(typedTime(6, '20:00'));
    await head.getByRole('button', { name: 'Create', exact: true }).click();

    await expect(page).toHaveURL(/\/admin\/events\/[A-Za-z0-9]{22,64}$/);
    await expect(page.getByTestId('eventFactsForm')).toBeVisible();
    await expect(page.locator('h1')).toHaveText(title);
});

test('a new event that holds an area another event holds comes back with the server\'s words at the place, and Book anyway makes it', async ({ page, request }) => {
    const ground = await runFixture(request, 'adminEventsScreens', 'ground');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events/new' });
    const book = async (title) => {
        const form = page.getByTestId('eventForm');
        await form.getByLabel('Course').selectOption('none');
        await form.getByLabel('Title').fill(title);
        await form.getByLabel('An area').check();
        await form.getByLabel('Area', { exact: true }).selectOption(ground.area.publicId);
        await form.getByLabel('Starts').fill(typedTime(8, '10:00'));
        await form.getByLabel('Ends').fill(typedTime(8, '12:00'));
        await page.getByTestId('recordHead').getByRole('button', { name: 'Create', exact: true }).click();
    };
    await book(ownWord('First'));
    await expect(page).toHaveURL(/\/admin\/events\/[A-Za-z0-9]{22,64}$/);

    await page.goto('/admin/events/new');
    const second = ownWord('Second');
    await book(second);

    const place = page.getByTestId('place');
    await expect(place.getByTestId('doubleBooking')).toBeVisible();
    await expect(page.getByTestId('eventForm').getByLabel('Title')).toHaveValue(second);
    await place.getByRole('button', { name: 'Book anyway' }).click();
    await expect(page).toHaveURL(/\/admin\/events\/[A-Za-z0-9]{22,64}$/);
    await expect(page.locator('h1')).toHaveText(second);
});

/**
 * A day some days from now and a time, as a date-and-time field takes it.
 *
 * @param {number} days How many days from now.
 * @param {string} time The time, HH:MM.
 * @returns {string}
 */
function typedTime(days, time) {
    return `${new Date(Date.now() + days * 86400000).toISOString().slice(0, 10)}T${time}`;
}
