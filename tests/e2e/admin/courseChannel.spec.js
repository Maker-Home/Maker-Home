// A course's Channel card (docs/design.md SLK-4, SLK-12), driven as an admin does on the development site's
// samples: on a sample course with no channel, Add a channel opens the Channels form in a modal with People
// fixed to the people who completed the course; a channel the chat plugin lists is chosen, the one dialog
// that confirms it is you is answered, and the card lists the channel, Last synced Not yet. A class of the
// course is then submitted from its roster, and the card, read again, lists the channel with its status.
// It needs a chat plugin in use that lists at least one channel not automatic yet, and a sample course
// with a class whose attendance can be submitted.

import { checkAccessibility } from '../helpers/accessibility.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from './adminSession.js';

/** The admin who keeps the channels and the courses: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/courses' };

test('an admin adds a channel to a sample course, submits a class of it and sees the channel with its status', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const modal = page.getByTestId('modalDialog');

    await page.getByRole('table').getByRole('link').first().click();
    const coursePage = page.url();
    const card = page.getByTestId('courseChannel');
    await expect(card).toContainText('Everyone who completes a class of this course is added. Nobody is removed.');
    await expect(card).toContainText('No channel.');

    await card.getByTestId('addCourseChannel').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByTestId('channelFixedPeople')).toContainText('People: Completed');
    await checkAccessibility(page);
    const existing = modal.getByLabel('Existing channel');
    const chosen = (await existing.locator('option').nth(1).textContent()).replace(/, private$/, '').trim();
    await existing.selectOption({ index: 1 });
    await modal.getByRole('button', { name: 'Add' }).click();

    await answerReauthentication(page, admin);

    const row = card.getByTestId('courseChannelRow').filter({ hasText: chosen });
    await expect(row).toBeVisible();
    await expect(row.getByTestId('courseChannelSynced')).toHaveText('Not yet');

    await page.getByTestId('classList').getByRole('link').first().click();
    await page.getByRole('link', { name: 'Attendance' }).click();
    await page.getByTestId('submitBox').locator('summary').click();
    await modal.getByRole('button', { name: /Submit attendance/ }).click();
    await expect(page.getByTestId('attendanceSubmitted')).toBeVisible();

    await openPage(page, new URL(coursePage).pathname);
    await expect(row.getByTestId('courseChannelStatus')).toHaveText('OK');
    await checkAccessibility(page);
});
