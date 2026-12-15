// A session's page is its form (docs/design.md D317), on a desktop, for a published open night: opened and
// left alone it holds no change, and a note typed on its first tab, Session, lights Save.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/**
 * Open the first session of the list whose title holds the words, and give its address.
 *
 * @param {import('@playwright/test').Page} page The admin's page.
 * @param {string} words Words of its title.
 * @returns {Promise<string>} The session's page's path.
 */
async function openEvent(page, words) {
    await openPage(page, `/admin/sessions?search=${encodeURIComponent(words)}`);
    await page.getByRole('link', { name: words }).first().click();
    await expect(page.getByTestId('eventFactsForm')).toBeVisible();

    return new URL(page.url()).pathname;
}

test('a session opened and left alone holds no change, and a note typed lights Save', async ({ page, request }) => {
    const night = await runFixture(request, 'adminSessionsScreens', 'openNight');
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/admin/sessions' });
    await openEvent(page, night.title);
    const head = page.getByTestId('recordHead');

    await expect(head.getByTestId('save')).toBeDisabled();
    await expect(head.getByTestId('unsavedChanges')).toHaveText('');
    await expect(head.locator('[data-mh-record-dot]:visible')).toHaveCount(0);

    await page.getByTestId('eventFactsForm').getByLabel('Note', { exact: true }).fill('Bring gloves.');
    await expect(head.getByTestId('save')).toBeEnabled();
    await expect(head.getByTestId('unsavedChanges')).not.toHaveText('');
});
