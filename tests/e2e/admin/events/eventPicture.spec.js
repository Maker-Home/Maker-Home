// An event's picture on the admin's screens (docs/design.md EVT-42), on a desktop: a draft event is made
// in the modal over the list with a picture chosen in the form's picture field, and its page's summary
// draws it; Edit, in the modal, sets another in its place, and the summary is redrawn in place with the
// new picture; the tick Remove the picture takes it away, and the summary says there is none. Each save
// says what it did in the notice, and the page is not loaded again.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** A picture of one pixel, a whole PNG, which the server reads the size of from its header. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

test('an admin adds a picture to a new event, replaces it from Edit and removes it', async ({ page, request }) => {
    await runFixture(request, 'adminEventsScreens', 'ground');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });
    const title = ownWord('Pictured');

    await page.getByRole('link', { name: 'New event' }).first().click();
    const form = page.getByTestId('modalDialog').getByTestId('eventForm');
    await expect(form).toBeVisible();
    await form.getByLabel('Course').selectOption('none');
    await form.getByLabel('Title').fill(title);
    await form.getByLabel('Picture', { exact: true }).setInputFiles({ name: 'first.png', mimeType: 'image/png', buffer: PIXEL });
    await form.getByRole('button', { name: 'Create the event' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The event was created.');
    const summary = page.getByTestId('summary');
    const first = summary.getByTestId('eventPictureImage');
    await expect(first).toBeVisible();
    const firstAddress = await first.getAttribute('src');
    expect(firstAddress).toMatch(/\/admin\/events\/[A-Za-z0-9]{22,64}\/pictures\/[A-Za-z0-9]{22}$/);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    await page.getByRole('link', { name: 'Edit', exact: true }).click();
    const edit = page.getByTestId('modalDialog').getByTestId('eventFactsForm');
    await expect(edit.getByTestId('eventPictureNow')).toBeVisible();
    await edit.getByLabel('Picture', { exact: true }).setInputFiles({ name: 'second.png', mimeType: 'image/png', buffer: PIXEL });
    await edit.getByRole('button', { name: 'Save the changes' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'The picture was saved.' })).toBeVisible();
    await expect(summary.getByTestId('eventPictureImage')).toBeVisible();
    expect(await summary.getByTestId('eventPictureImage').getAttribute('src'), 'A picture set in place of another is a new picture').not.toBe(firstAddress);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'The save redraws the page in place').toBe(true);

    await page.getByRole('link', { name: 'Edit', exact: true }).click();
    const again = page.getByTestId('modalDialog').getByTestId('eventFactsForm');
    await again.getByLabel('Remove the picture').check();
    await again.getByRole('button', { name: 'Save the changes' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'The picture was removed.' })).toBeVisible();
    await expect(summary.getByTestId('noPicture')).toHaveText('No picture.');
    await expect(summary.getByTestId('eventPictureImage')).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'The removal redraws the page in place').toBe(true);
});
