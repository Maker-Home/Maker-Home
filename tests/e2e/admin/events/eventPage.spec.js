// An event's page is its form (docs/design.md D317), on a desktop, for a published open night: opened and
// left alone it holds no change; a note typed lights Save and "Unsaved changes"; a registration canceled
// over it asks nothing and keeps the note; Cancel the event over it asks first, and the canceled page
// closes every field. Each press acts in place.
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The question the page asks before it is left, or redrawn, with changes not saved. */
const LEAVE = 'Leave this page? Changes you made are not saved.';

/**
 * Open the first event of the list whose title holds the words, and give its address.
 *
 * @param {import('@playwright/test').Page} page The admin's page.
 * @param {string} words Words of its title.
 * @returns {Promise<string>} The event's page's path.
 */
async function openEvent(page, words) {
    await openPage(page, `/admin/events?search=${encodeURIComponent(words)}`);
    await page.getByRole('link', { name: words }).first().click();
    await expect(page.getByTestId('eventFactsForm')).toBeVisible();

    return new URL(page.url()).pathname;
}

test('an event opened and left alone holds no change, and a note typed lights Save', async ({ page, request }) => {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });
    await openEvent(page, night.title);
    const head = page.getByTestId('recordHead');

    await expect(head.getByTestId('save')).toBeDisabled();
    await expect(head.getByTestId('unsavedChanges')).toHaveText('');
    await expect(head.locator('[data-mh-record-dot]:visible')).toHaveCount(0);

    await page.getByTestId('eventFactsForm').getByLabel('A note for this one').fill('Bring gloves.');
    await expect(head.getByTestId('save')).toBeEnabled();
    await expect(head.getByTestId('unsavedChanges')).not.toHaveText('');
});

test('a registration canceled over a typed note asks nothing, and Cancel the event asks first and closes every field', async ({ page, request }) => {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/events' });
    await openEvent(page, night.title);
    const form = page.getByTestId('eventFactsForm');
    const asked = [];
    page.on('dialog', (dialog) => {
        asked.push(dialog.message());
        if (dialog.message() === LEAVE) {
            dialog.accept();
        } else {
            dialog.dismiss();
        }
    });

    await form.getByLabel('A note for this one').fill('Bring gloves.');
    const row = page.getByTestId('registrantsList').locator('[data-testid="cancelRegistrant"]').first();
    if (await row.count() > 0) {
        await row.locator('summary').click();
        await page.getByRole('dialog').getByRole('button', { name: 'Cancel registration' }).click();
        await expect(page.getByTestId('notice')).toBeVisible();
        await expect(form.getByLabel('A note for this one')).toHaveValue('Bring gloves.');
    }

    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('cancelBox').getByText('Cancel the event', { exact: true }).click();
    await page.getByRole('dialog').getByLabel('Reason').fill('The instructor is ill.');
    await page.getByRole('dialog').getByRole('button', { name: 'Cancel event' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The event was canceled.' })).toBeVisible();
    await expect(form.getByLabel('A note for this one')).toBeDisabled();
    expect(asked, 'Only Cancel the event asked first, and nothing before it').toEqual([LEAVE]);
});
