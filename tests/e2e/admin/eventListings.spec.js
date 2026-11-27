// Where an event is posted, on the admins' screens (docs/design.md EVT-13, EVT-38), on a desktop: a class
// made in the modal over the list with the first place of its "Post to" unticked is published, and its
// card "Posted to" says that place is off; a second class made with every tick as its default is
// published, and the card, read again while its listings are written, says that place is posted. Both
// presses of Publish act in place.

import { runFixture } from '../helpers/fixtures.js';
import { expect, test } from '../helpers/watch.js';
import { signInAsAdmin } from './adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** How long the card is read again for while a worker writes the listings, in milliseconds. */
const WRITTEN = 30000;

test('a place switched off on one event stays off there, and a second event published is posted there', async ({ page, request }) => {
    const ground = await runFixture(request, 'adminEventsScreens', 'ground');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });

    const place = await makeClass(page, ground, 3, true);
    await publish(page);
    const off = page.getByTestId('eventListing').filter({ hasText: place });
    await expect(off.getByTestId('listingStatus')).toHaveText('Off');

    await page.goto('/admin/events');
    await makeClass(page, ground, 4, false);
    await publish(page);
    const eventPath = new URL(page.url()).pathname;
    await expect(async () => {
        await page.goto(eventPath);
        await expect(page.getByTestId('eventListing').filter({ hasText: place }).getByTestId('listingStatus')).toHaveText(/Posted|Waiting for you/, { timeout: 1000 });
    }).toPass({ timeout: WRITTEN });
});

/**
 * Make a class of the fixture's course in the modal over the list, in its area, some days from now.
 *
 * @param {import('@playwright/test').Page} page
 * @param {{course: {publicId: string}, area: {publicId: string}}} ground
 * @param {number} days How many days from now it meets.
 * @param {boolean} untickFirst Whether the first place of its "Post to" is unticked.
 * @returns {Promise<string>} The name of the first place.
 */
async function makeClass(page, ground, days, untickFirst) {
    await page.getByRole('link', { name: 'New event' }).first().click();
    const form = page.getByTestId('modalDialog').getByTestId('eventForm');
    await expect(form).toBeVisible();
    await form.getByLabel('Course').selectOption(ground.course.publicId);
    await form.getByLabel('Required: people register here').check();
    await form.getByLabel('An area').check();
    await form.getByLabel('Area', { exact: true }).selectOption(ground.area.publicId);
    const day = new Date(Date.now() + days * 86400000).toISOString().slice(0, 10);
    await form.getByLabel('Starts').fill(`${day}T18:00`);
    await form.getByLabel('Ends').fill(`${day}T20:00`);
    const ticks = form.getByTestId('listingTicks-class');
    await expect(ticks).toBeVisible();
    const first = ticks.locator('label.form-check').first();
    const place = (await first.textContent() || '').trim();
    if (untickFirst) {
        await first.locator('input').uncheck();
    }
    await form.getByRole('button', { name: 'Create the event' }).click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The event was created.');

    return place;
}

/**
 * Publish the event whose page is open, in place.
 *
 * @param {import('@playwright/test').Page} page
 */
async function publish(page) {
    await page.getByTestId('publishBox').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Publish it' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The event was published.' })).toBeVisible();
    await expect(page.getByTestId('state')).toHaveText('Published');
}
