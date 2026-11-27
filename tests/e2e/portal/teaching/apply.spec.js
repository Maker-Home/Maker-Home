// Classes, for a member who teaches nothing (docs/design.md EVT-41, POR-12), at 390 pixels: a member in
// good standing opens Classes, where a new course with no instructors stands under "Courses that need
// teachers", and the page offers Interested in teaching a course. Its form, opened for that course, has
// the course chosen and asks What you know about it, required; Submit sends it, and
// Classes says "Application sent", marks the course "Waiting for an answer" and lists it under "Your
// applications". Withdraw, behind its "are you sure", takes it back and says so.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsPortalMember } from '../shell/portalPages.js';

/** The phone's width the page is made for. */
const PHONE = 390;

test.describe('at 390 pixels', () => {
    test.use({ viewport: { width: PHONE, height: 800 } });

    test('a member applies to teach a course that needs teachers and withdraws the application', async ({ page, request }) => {
        const course = await runFixture(request, 'adminCoursesScreens', 'forMembers');
        await signInAsPortalMember(page, request, '/portal/classes');
        await openPage(page, '/portal/classes');

        await expect(page.getByTestId('teachingClasses')).toHaveCount(0);
        const card = page.getByTestId('courseNeedsTeachers').filter({ hasText: course.name });
        await expect(card).toBeVisible();
        await expect(page.getByTestId('interestedInTeaching')).toHaveText('Interested in teaching a course');
        await checkNoSidewaysScroll(page);

        await openPage(page, `/portal/teaching/applications/new?courseId=${course.publicId}`);
        const form = page.getByTestId('applyToTeachForm');
        await expect(form.getByLabel('Course')).toHaveValue(course.publicId);
        await expect(form.getByLabel('What you know about it')).toHaveAttribute('required', '');
        await form.getByLabel('What you know about it').fill('I have taught this at home for years.');
        await form.getByRole('button', { name: 'Submit' }).click();

        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Application sent');
        await expect(card.getByTestId('applicationWaiting')).toHaveText('Waiting for an answer');
        const applied = page.getByTestId('instructorApplication').filter({ hasText: course.name });
        await expect(applied).toContainText('I have taught this at home for years.');
        await checkNoSidewaysScroll(page);

        await applied.getByTestId('withdrawApplication').locator('summary').click();
        await page.getByTestId('modalDialog').getByRole('button', { name: 'Withdraw' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Application withdrawn');
        await expect(card.getByTestId('applicationWaiting')).toHaveCount(0);
    });
});
