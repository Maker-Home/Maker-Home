// The admins' event screens, driven as an admin schedules (docs/design.md W-39 as far as the first slice
// of events goes, W-54, EVT-15), on a desktop: a class of a course made in the modal over the list, in a
// area, of a category, on a day and a time typed in the organization's zone, its prices and seats read
// from its course, its location in Edit, published and seen by a visitor on the public
// calendar; then moved in Edit, with its reason, and canceled, with its own. An open night
// repeated weekly from Edit is on the public calendar each week, and its run's end is on its page. An area held for
// a private use is on the admins' list, one press from Views, steps from its page and is on no public
// page. At 360 pixels, an instructor of an open night is found by their address, named on its page and
// taken off. The forms each pass the checks every page owes, by their own address, with script on.
// The presses of an event's page act in place (public/assets/parts.js): a mark set on the window before
// Publish, Edit, Cancel and Remove survives each, so the page was not loaded again, and each says
// what it did in the notice.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('an admin schedules a class of a course, publishes it, sees it on the public calendar, moves it and cancels it', async ({ page, request, newContext }) => {
    const ground = await runFixture(request, 'adminEventsScreens', 'ground');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });

    await page.getByRole('link', { name: 'New event' }).first().click();
    const form = page.getByTestId('modalDialog').getByTestId('eventForm');
    await expect(form).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/events$/);
    // A class is sent none of its course's facts: its name, text, categories and who can come are the course's.
    await form.getByLabel('Course').selectOption(ground.course.publicId);
    // A class's prices and seats are its course's: the form's own fields hide while a course is chosen.
    await expect(form.getByTestId('ownPricesAndSeats')).toBeHidden();
    await form.getByLabel('Required: people register here').check();
    await form.getByLabel('An area').check();
    await form.getByLabel('Area', { exact: true }).selectOption(ground.area.publicId);
    await form.getByLabel('Starts').fill(typedTime(3, '18:00'));
    await form.getByLabel('Ends').fill(typedTime(3, '20:00'));
    // The prices and the seats are not sent: the server reads them from the course.
    await form.getByRole('button', { name: 'Create the event' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The event was created.');
    await expect(page).toHaveURL(/\/admin\/events\/[A-Za-z0-9]{22,64}$/);
    const eventPath = new URL(page.url()).pathname;
    const eventId = eventPath.split('/').pop();
    await expect(page.getByTestId('state')).toHaveText('Draft');
    await expect(page.getByTestId('memberPrice')).not.toHaveText('None stated');
    await expect(page.getByTestId('nonmemberPrice')).not.toHaveText('None stated');
    await openAdminPage(page, eventPath);

    // Edit draws the course's prices and seats read only, and its date and time and location after them.
    await page.getByRole('link', { name: 'Edit', exact: true }).click();
    const edit = page.getByTestId('modalDialog').getByTestId('eventFactsForm');
    await expect(edit.getByTestId('classPricesAndSeats')).toContainText('Edit them on the course');
    await expect(edit.getByTestId('dateAndTime')).toBeVisible();
    await expect(edit.getByLabel('Location', { exact: true })).not.toHaveValue('');
    await openAdminPage(page, eventPath);
    await markTheWindow(page);

    await page.getByTestId('publishBox').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Publish it' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The event was published. It is on the calendar now.' })).toBeVisible();
    await expect(page.getByTestId('state')).toHaveText('Published');
    expect(await notLoaded(page), 'Publish redraws the page in place').toBe(true);

    const visitor = await (await newContext()).newPage();
    await visitor.goto('/');
    await expect(visitor.locator(`a[href$="/events/${eventId}"]`).first()).toBeAttached();

    await page.getByRole('link', { name: 'Edit', exact: true }).click();
    const move = page.getByTestId('modalDialog').getByTestId('eventFactsForm');
    await expect(move.getByLabel('Reason')).toBeHidden();
    await move.getByLabel('Starts').first().fill(typedTime(4, '18:00'));
    await move.getByLabel('Ends').first().fill(typedTime(4, '20:00'));
    await move.getByLabel('Reason').fill('The room was needed that evening.');
    await move.getByRole('button', { name: 'Save the changes', exact: true }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The event was changed.' })).toBeVisible();
    await expect(page.getByTestId('moved')).toContainText('The room was needed that evening.');
    expect(await notLoaded(page), 'the save of Edit closes the modal into the page redrawn in place').toBe(true);

    await page.getByTestId('cancelBox').locator('summary').click();
    const cancel = page.getByTestId('modalDialog');
    await cancel.getByLabel('Reason').fill('The instructor is ill.');
    await cancel.getByRole('button', { name: 'Cancel it' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The event was canceled.' })).toBeVisible();
    await expect(page.getByTestId('canceled')).toContainText('The instructor is ill.');
    await expect(page.getByTestId('cancelBox')).toHaveCount(0);
    expect(await notLoaded(page), 'Cancel redraws the page in place').toBe(true);

    await visitor.goto('/');
    await expect(visitor.locator(`a[href$="/events/${eventId}"]`).first()).toBeAttached();
});

test('an open night repeated weekly is on the public calendar each week and its page says when the run ends', async ({ page, request, newContext }) => {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });

    await page.getByRole('link', { name: 'Edit', exact: true }).click();
    const dialog = page.getByTestId('modalDialog');
    await expect(dialog.getByLabel('Repeat', { exact: true })).toHaveValue('');
    await expect(dialog.getByTestId('repeatEnds')).toBeHidden();
    await dialog.getByLabel('Repeat', { exact: true }).selectOption('weekly');
    await dialog.getByLabel('After').check();
    await dialog.getByLabel('Occurrences').fill('3');
    await dialog.getByRole('button', { name: 'Save the changes', exact: true }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'Created 2 events.' })).toBeVisible();
    await expect(page.getByTestId('runRule')).toContainText(', 3 times');

    await openAdminPage(page, '/admin/events?state=published');
    const ids = await page.getByTestId('events').getByRole('link', { name: night.title }).evaluateAll((links) => links.map((link) => new URL(link.href).pathname.split('/').pop()));
    expect(ids).toHaveLength(3);

    const visitor = await (await newContext()).newPage();
    await visitor.goto('/');
    for (const id of ids) {
        await expect(visitor.locator(`a[href$="/events/${id}"]`).first()).toBeAttached();
    }
});

test('an area held for a private use is on the admins\' list, on no public page, and refused to a visitor at its address with the way to sign in', async ({ page, request, newContext }) => {
    const ground = await runFixture(request, 'adminEventsScreens', 'ground');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });
    const title = ownWord('Held');

    await openPage(page, '/admin/events/new?hold=1');
    const form = page.getByTestId('eventForm');
    await expect(form.getByRole('group', { name: 'A private use of an area' }).getByLabel('Yes')).toBeChecked();
    await form.getByLabel('Title').fill(title);
    await form.getByLabel(ground.category.name).check();
    await form.getByLabel('Area', { exact: true }).selectOption(ground.area.publicId);
    await form.getByLabel('Starts').fill(typedTime(5, '12:00'));
    await form.getByLabel('Ends').fill(typedTime(5, '15:00'));
    await form.getByRole('button', { name: 'Book the area' }).click();
    await expect(page.getByTestId('state')).toHaveText('Private');
    await expect(page.getByTestId('publishBox')).toHaveCount(0);
    const eventId = new URL(page.url()).pathname.split('/').pop();

    // The list's bar: the built-in view Private is one press from Views, and the event's page steps
    // through that list and comes back to it with Back.
    await openAdminPage(page, '/admin/events');
    await page.getByTestId('views').locator('summary').click();
    await page.getByTestId('views').getByRole('link', { name: 'Private' }).click();
    await expect(page).toHaveURL(/\/admin\/events\?state=private&view=built-in-private$/);
    await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Private');
    await expect(page.getByTestId('events').getByRole('link', { name: title })).toHaveCount(1);
    await page.getByTestId('events').getByRole('link', { name: title }).click();
    await expect(page.getByTestId('place')).toHaveText(/^\d+ of \d+$/);
    await page.getByTestId('back').click();
    await expect(page).toHaveURL(/\/admin\/events\?state=private&view=built-in-private$/);

    // Nothing set on the bar is sent until Apply.
    await page.getByTestId('pill-state').locator('summary').click();
    await page.getByTestId('pill-state').getByLabel('Draft').check();
    await expect(page).toHaveURL(/state=private/);
    await page.getByTestId('apply').click();
    await expect(page).toHaveURL(/\/admin\/events\?state=draft/);

    const visitor = await (await newContext()).newPage();
    await visitor.goto('/');
    await expect(visitor.getByText(title)).toHaveCount(0);
    expectErrorStatus(visitor, `/events/${eventId}`, 403);
    const answer = await visitor.goto(`/events/${eventId}`);
    expect(answer?.status()).toBe(403);
    await expect(visitor.getByTestId('refusal')).toHaveAttribute('data-code', 'permissionMissing');
    await expect(visitor.getByTestId('signInLink')).toBeVisible();
});

test('at 360 pixels an admin names an instructor of an open night, found by their address, and takes them off', async ({ page, request }) => {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });
    await page.setViewportSize({ width: NARROWEST, height: 740 });

    await openPage(page, nightPath);
    const card = page.getByTestId('instructors');
    await expect(card).toContainText('No instructors yet');
    await card.getByRole('link', { name: 'Add an instructor' }).click();
    await expect(page).toHaveURL(new RegExp(`${nightPath}/instructors/new$`));
    await openPage(page, `${nightPath}/instructors/new?find=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();

    await expect(page).toHaveURL(new RegExp(`${nightPath}$`));
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Instructor added.');
    await expect(card.getByTestId('instructor')).toHaveCount(1);
    await checkNoSidewaysScroll(page);

    await markTheWindow(page);
    await card.getByTestId('removeInstructor').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Remove' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'Instructor removed.' })).toBeVisible();
    await expect(card).toContainText('No instructors yet');
    expect(await notLoaded(page), 'Remove redraws the instructors in place').toBe(true);
});

/**
 * Set the mark on the window that a load of the page would clear.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function markTheWindow(page) {
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
}

/**
 * Whether the page was loaded again since the mark was set.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<boolean>}
 */
async function notLoaded(page) {
    return page.evaluate(() => window.mhNotLoaded === true);
}

/**
 * A day and a time of day as a date-and-time field takes them: some days from today, at a time of day
 * in the organization's zone. A day of the browser's clock is close enough, since every time is days ahead.
 *
 * @param {number} days How many days from today.
 * @param {string} time The time of day, `HH:MM`.
 * @returns {string}
 */
function typedTime(days, time) {
    return `${new Date(Date.now() + days * 86400000).toISOString().slice(0, 10)}T${time}`;
}
