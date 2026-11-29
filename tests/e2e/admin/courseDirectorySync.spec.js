// A course's Synced course directory card (docs/design.md SLK-4, SLK-12), driven as an admin does on the
// development site's samples: on a sample course with no directory sync, the card's Sync to button leads to
// the page that adds a directory sync, its directory fixed to the course; a channel the chat plugin lists is
// chosen, the one dialog that confirms it is you is answered, and the course's page, where Sync leads back,
// lists the channel on the card, Last synced Not yet. A class of the course is then submitted from its roster, and the card, read again, lists the
// channel with its status. It needs one chat plugin enabled that syncs channels and lists at least one
// channel not synced yet, and a sample course with a class whose attendance can be submitted.

import { checkAccessibility } from '../helpers/accessibility.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from './adminSession.js';

/** The admin who keeps the directory syncs and the courses: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/courses' };

test('an admin syncs a sample course to a channel, submits a class of it and sees the channel with its status', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const modal = page.getByTestId('modalDialog');

    await page.getByRole('table').getByRole('link').first().click();
    const coursePage = page.url();
    const card = page.getByTestId('courseDirectorySync');
    await expect(card).toContainText('Synced course directory');
    await expect(card).toContainText('Everyone who completes a class of this course is added to the channel.');
    await expect(card).toContainText('Not synced.');

    const add = card.getByTestId('addCourseDirectorySync');
    await expect(add).toHaveText(/^Sync to /);
    await add.click();
    const form = page.getByTestId('directorySyncForm');
    await expect(form).toBeVisible();
    await expect(form.getByTestId('directorySyncFixedPart')).toContainText('Course directory: ');
    await checkAccessibility(page);
    const existing = form.getByLabel('Existing channel');
    const chosen = (await existing.locator('option').nth(1).textContent()).replace(/, private$/, '').trim();
    await existing.selectOption({ index: 1 });
    await page.getByTestId('save').click();

    await answerReauthentication(page, admin);

    const row = card.getByTestId('courseDirectorySyncRow').filter({ hasText: `: ${chosen}` });
    await expect(row).toBeVisible();
    await expect(row.getByTestId('courseDirectorySyncSynced')).toHaveText('Not yet');

    await page.getByTestId('classList').getByRole('link').first().click();
    await page.getByRole('link', { name: 'Attendance' }).click();
    await page.getByTestId('submitBox').locator('summary').click();
    await modal.getByRole('button', { name: /Submit attendance/ }).click();
    await expect(page.getByTestId('attendanceSubmitted')).toBeVisible();

    await openPage(page, new URL(coursePage).pathname);
    await expect(row.getByTestId('courseDirectorySyncStatus')).toHaveText('OK');
    await checkAccessibility(page);
});
