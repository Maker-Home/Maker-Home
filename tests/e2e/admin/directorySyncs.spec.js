// The Directory sync page (docs/design.md SLK-4), driven as an admin does on the development site's
// samples: Add a directory sync leads to its page, which is its form, a sample channel the chat plugin
// lists is chosen and synced with the Member directory, the one dialog that confirms it is you is answered
// over that page, and the sync is listed with Removes people Yes and Last synced Not yet. It needs a chat plugin enabled
// that syncs channels and lists at least one channel not synced yet.

import { checkAccessibility } from '../helpers/accessibility.js';
import { expect, test } from '../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from './adminSession.js';

/** The admin who keeps the directory syncs: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/directorySyncs' };

test('an admin syncs a sample channel with the Member directory and sees it listed', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);

    await page.getByRole('link', { name: 'Add a directory sync' }).click();
    const form = page.getByTestId('directorySyncForm');
    await expect(form).toBeVisible();
    await expect(form.getByLabel('An existing channel')).toBeChecked();
    await checkAccessibility(page);
    const existing = form.getByLabel('Existing channel');
    const chosen = (await existing.locator('option').nth(1).textContent()).replace(/, private$/, '').trim();
    await existing.selectOption({ index: 1 });
    await form.getByLabel('Member directory', { exact: true }).check();
    await expect(form).toContainText('Chat service: ');
    await expect(form).toContainText('People are added within ten minutes.');
    await page.getByTestId('save').click();

    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText(`channel ${chosen} is now synced.`);
    const row = page.getByTestId('directorySyncRow').filter({ hasText: `: ${chosen}` });
    await expect(row).toBeVisible();
    await expect(row.getByTestId('directorySyncPart')).toHaveText('Member directory');
    await expect(row.getByTestId('directorySyncRemoves')).toHaveText('Yes');
    await expect(row.getByTestId('directorySyncSynced')).toHaveText('Not yet');
    await checkAccessibility(page);
});
