// The Channels screen (docs/design.md SLK-4), driven as an admin does on the development site's samples:
// Add a channel opens the form in a modal over the list, a sample channel the chat plugin lists is chosen
// and made a directory sync for Members, the one dialog that confirms it is you is answered, and the channel is
// listed with Removes people Yes and Last synced Not yet. It needs a chat plugin in use that lists at least
// one channel not synced yet.

import { checkAccessibility } from '../helpers/accessibility.js';
import { expect, test } from '../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from './adminSession.js';

/** The admin who keeps the channels: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/directorySyncs' };

test('an admin makes a sample channel a directory sync for Members and sees it listed', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const modal = page.getByTestId('modalDialog');

    await page.getByRole('link', { name: 'Add a channel' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('An existing channel')).toBeChecked();
    await checkAccessibility(page);
    const existing = modal.getByLabel('Existing channel');
    const chosen = (await existing.locator('option').nth(1).textContent()).replace(/, private$/, '').trim();
    await existing.selectOption({ index: 1 });
    await modal.getByLabel('Members', { exact: true }).check();
    await expect(modal).toContainText('People are added within ten minutes.');
    await modal.getByRole('button', { name: 'Add' }).click();

    await answerReauthentication(page, admin);

    const row = page.getByTestId('channelRow').filter({ hasText: chosen });
    await expect(row).toBeVisible();
    await expect(row.getByTestId('channelPeople')).toHaveText('Members');
    await expect(row.getByTestId('channelRemoves')).toHaveText('Yes');
    await expect(row.getByTestId('channelSynced')).toHaveText('Not yet');
    await checkAccessibility(page);
});
