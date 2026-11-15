// The admins' event screens, driven as an admin schedules (docs/design.md W-39 as far as the first slice
// of events goes, W-54, EVT-15), on a desktop: a class of a course made in the modal over the list, in a
// room, of a category, on a day and a time typed where the organization is, published and seen by a
// visitor on the public calendar; then moved, with its reason, and canceled, with its own. An open night
// repeated weekly is on the public calendar each week, and its run's end is on its page. A room held for
// a private use is on the admins' list and on no public page. The forms each pass the checks every page
// owes, by their own address, with script on.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('an admin schedules a class of a course, publishes it, sees it on the public calendar, moves it and cancels it', async ({ page, request, newContext }) => {
    const ground = await runFixture(request, 'adminEventsScreens', 'ground');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });
    const title = ownWord('A class');

    await page.getByRole('link', { name: 'New event' }).first().click();
    const form = page.getByTestId('modalDialog').getByTestId('eventForm');
    await expect(form).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/events$/);
    await form.getByLabel('Title').fill(title);
    await form.getByLabel('Course').selectOption(ground.course.publicId);
    await form.getByLabel(ground.category.name).check();
    await form.getByLabel('Everyone').check();
    await form.getByLabel('Registers here').check();
    await form.getByLabel('A room').check();
    await form.getByLabel('Room', { exact: true }).selectOption(ground.room.publicId);
    await form.getByLabel('Starts').fill(typedTime(3, '18:00'));
    await form.getByLabel('Ends').fill(typedTime(3, '20:00'));
    // The prices and the seats are left empty, so the server takes them from the course.
    await form.getByRole('button', { name: 'Make the event' }).click();

    await expect(page.getByTestId('done')).toHaveText('The event was made.');
    await expect(page).toHaveURL(/\/admin\/events\/[A-Za-z0-9]{22,64}$/);
    const eventPath = new URL(page.url()).pathname;
    const eventId = eventPath.split('/').pop();
    await expect(page.getByTestId('state')).toHaveText('Draft');
    await expect(page.getByTestId('memberPrice')).not.toHaveText('None stated');
    await expect(page.getByTestId('nonmemberPrice')).not.toHaveText('None stated');
    await openAdminPage(page, eventPath);

    await page.getByTestId('publishBox').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Publish it' }).click();
    await expect(page.getByTestId('done')).toHaveText('The event was published. It is on the calendar now.');
    await expect(page.getByTestId('state')).toHaveText('Published');

    const visitor = await (await newContext()).newPage();
    await visitor.goto('/events');
    await expect(visitor.locator(`a[href$="/events/${eventId}"]`).first()).toBeAttached();

    await page.getByRole('link', { name: 'Move' }).click();
    const move = page.getByTestId('modalDialog').getByTestId('eventMeetingsForm');
    await move.getByLabel('Starts').first().fill(typedTime(4, '18:00'));
    await move.getByLabel('Ends').first().fill(typedTime(4, '20:00'));
    await move.getByLabel('Why it moved').fill('The room was needed that evening.');
    await move.getByRole('button', { name: 'Move it' }).click();
    await expect(page.getByTestId('done')).toHaveText('The times and the place were saved.');
    await expect(page.getByTestId('moved')).toContainText('The room was needed that evening.');

    await page.getByTestId('cancelBox').locator('summary').click();
    const cancel = page.getByTestId('modalDialog');
    await cancel.getByLabel('Why it is canceled').fill('The instructor is ill.');
    await cancel.getByRole('button', { name: 'Cancel it' }).click();
    await expect(page.getByTestId('done')).toHaveText('The event was canceled.');
    await expect(page.getByTestId('canceled')).toContainText('The instructor is ill.');
    await expect(page.getByTestId('cancelBox')).toHaveCount(0);

    await visitor.goto('/events');
    await expect(visitor.locator(`a[href$="/events/${eventId}"]`).first()).toBeAttached();
});

test('an open night repeated weekly is on the public calendar each week and its page says when the run ends', async ({ page, request, newContext }) => {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });

    await page.getByRole('link', { name: 'Repeat' }).click();
    const dialog = page.getByTestId('modalDialog');
    await dialog.getByLabel('Every so many weeks').check();
    await dialog.getByLabel('How many weeks apart').fill('1');
    await dialog.getByLabel('How many more events').fill('2');
    await dialog.getByRole('button', { name: 'Go on' }).click();
    await expect(dialog.getByTestId('repeatCount')).toHaveText('This makes 2 more events, every week, after this one.');
    await dialog.getByRole('button', { name: 'Make 2 events' }).click();
    await expect(page.getByTestId('done')).toHaveText('2 more events were made.');
    await expect(page.getByTestId('runEnds')).toContainText('The run ends on');

    await openAdminPage(page, '/admin/events?state=published');
    const ids = await page.getByTestId('events').getByRole('link', { name: night.title }).evaluateAll((links) => links.map((link) => new URL(link.href).pathname.split('/').pop()));
    expect(ids).toHaveLength(3);

    const visitor = await (await newContext()).newPage();
    await visitor.goto('/events');
    for (const id of ids) {
        await expect(visitor.locator(`a[href$="/events/${id}"]`).first()).toBeAttached();
    }
});

test('a room held for a private use is on the admins\' list and on no public page', async ({ page, request, newContext }) => {
    const ground = await runFixture(request, 'adminEventsScreens', 'ground');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });
    const title = ownWord('Held');

    await openPage(page, '/admin/events/new?hold=1');
    const form = page.getByTestId('eventForm');
    await expect(form.getByLabel('Private')).toBeChecked();
    await form.getByLabel('Title').fill(title);
    await form.getByLabel(ground.category.name).check();
    await form.getByLabel('Room', { exact: true }).selectOption(ground.room.publicId);
    await form.getByLabel('Starts').fill(typedTime(5, '12:00'));
    await form.getByLabel('Ends').fill(typedTime(5, '15:00'));
    await form.getByRole('button', { name: 'Hold the room' }).click();
    await expect(page.getByTestId('state')).toHaveText('Private');
    await expect(page.getByTestId('publishBox')).toHaveCount(0);
    const eventId = new URL(page.url()).pathname.split('/').pop();

    await openAdminPage(page, '/admin/events?state=private');
    await expect(page.getByTestId('events').getByRole('link', { name: title })).toHaveCount(1);

    const visitor = await (await newContext()).newPage();
    await visitor.goto('/events');
    await expect(visitor.getByText(title)).toHaveCount(0);
    expectErrorStatus(visitor, `/events/${eventId}`, 404);
    const answer = await visitor.goto(`/events/${eventId}`);
    expect(answer?.status()).toBe(404);
});

/**
 * A day and a time of day as a date-and-time field takes them: some days from today, at a time of day
 * where the organization is. A day of the browser's clock is close enough, since every time is days ahead.
 *
 * @param {number} days How many days from today.
 * @param {string} time The time of day, `HH:MM`.
 * @returns {string}
 */
function typedTime(days, time) {
    return `${new Date(Date.now() + days * 86400000).toISOString().slice(0, 10)}T${time}`;
}
