// The instructor's cards on the page of classes (docs/design.md POR-12, EVT-18, CERT-11), at 390 pixels: an
// admin who manages events adds themselves to a course's list of instructors and opens Classes, where
// "Classes that need a teacher" and "Courses you teach" stand under Classes. The course is Active; Mark not
// active and then Mark active each take one press and say so. Offer to teach for the course asks its
// dates, the first required, and an offer the server refuses, since the new course has no demand behind
// it, comes back on the form in the server's words with the date typed kept.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these screens are for: one whose role manages events, courses among them. */
const AS_ADMIN = { fixture: 'adminCoursesScreens', method: 'admin' };

/** The phone's width the board is made for. */
const PHONE = 390;

/**
 * A moment some days ahead, as a field of a date and a time takes it.
 *
 * @param {number} days How many days ahead.
 * @returns {string} The moment, `YYYY-MM-DDTHH:mm`.
 */
function daysAhead(days) {
    const at = new Date(Date.now() + days * 86400000);
    const two = (value) => String(value).padStart(2, '0');
    return `${at.getFullYear()}-${two(at.getMonth() + 1)}-${two(at.getDate())}T18:00`;
}

test.describe('at 390 pixels', () => {
    test.use({ viewport: { width: PHONE, height: 800 } });

    test('an instructor marks themselves not active and active again, and an offer refused stays on its form', async ({ page, request }) => {
        const course = await runFixture(request, 'adminCoursesScreens', 'forMembers');
        const coursePath = `/admin/courses/${course.publicId}`;
        const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: coursePath });
        const name = (await page.getByRole('heading', { level: 1 }).textContent()).trim();
        await openPage(page, `${coursePath}/instructors/new?find=${encodeURIComponent(admin.address)}`);
        await page.getByTestId('addThisInstructor').first().click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toBeVisible();

        await openPage(page, '/portal/classes');
        await expect(page.getByTestId('needTeacher')).toBeVisible();
        const taught = page.getByTestId('taughtCourse').filter({ hasText: name });
        await expect(taught.getByTestId('courseActive')).toHaveText('Active');
        await checkNoSidewaysScroll(page);

        await taught.getByTestId('markNotActive').click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Marked not active');
        await expect(taught.getByTestId('courseNotActive')).toHaveText('Not active');
        await taught.getByTestId('markActive').click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Marked active');
        await expect(taught.getByTestId('courseActive')).toHaveText('Active');

        await openPage(page, `/portal/teaching/offers/new?courseId=${course.publicId}`);
        const form = page.getByTestId('offerToTeachForm');
        await expect(page.getByText(name)).toBeVisible();
        await expect(form.getByLabel('Date', { exact: true })).toHaveAttribute('required', '');
        const date = daysAhead(10);
        await form.getByLabel('Date', { exact: true }).fill(date);
        await form.getByLabel('Note').fill('Evenings suit me.');
        await form.getByRole('button', { name: 'Submit' }).click();
        await expect(page.getByTestId('refusal').first()).toBeVisible();
        await expect(page.getByTestId('offerToTeachForm').getByLabel('Date', { exact: true })).toHaveValue(date);
        await checkNoSidewaysScroll(page);
    });
});
