// The admin screens for courses (docs/design.md EVT-1, EVT-5, AGE-4), on a desktop and at 360 pixels:
// a course made in the modal over the list, with a default left empty read back as no default and a
// price of zero read back as free; its lines for the age bands set, one question for each band the
// server answers, and saved together; edited in the modal; and retired from behind the box that asks
// first. A person whose role only views events sees the courses and no way to change one.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one whose role manages events, courses among them. */
const AS_ADMIN = { fixture: 'adminCoursesScreens', method: 'admin' };

/** One whose role only views events. */
const AS_VIEWER = { fixture: 'adminCoursesScreens', method: 'viewer' };

test('a course is made in the modal, its lines are set, it is edited and it is retired', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Course');

    await openPage(page, '/admin/courses');
    await page.getByTestId('newCourse').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/courses$/);
    await modal.getByLabel('Name', { exact: true }).fill(name);
    await modal.getByLabel('Description').fill('A sample course.\nBring closed shoes.');
    await modal.getByLabel('A member\'s price').fill('0');
    await modal.getByLabel('Materials fee').fill('12.50');
    await modal.getByLabel('Length of a meeting, in minutes').fill('120');
    await modal.getByLabel('Seats').fill('6');
    await modal.getByRole('button', { name: 'Make the course' }).click();

    await expect(modal).toBeHidden();
    await expect(page.getByTestId('done')).toHaveText('The course was made.');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    await expect(page.getByTestId('memberPrice')).toHaveText('Free');
    await expect(page.getByTestId('nonmemberPrice')).toHaveText('No default');
    await expect(page.getByTestId('materialsFee')).toHaveText(/^12\.50 /);
    await expect(page.getByTestId('length')).toHaveText('2 hours');
    const coursePath = new URL(page.url()).pathname;
    await openPage(page, coursePath);

    const lines = page.getByTestId('ageLinesForm');
    const questions = lines.locator('fieldset.mh-choices');
    await expect(questions.first()).toBeVisible();
    expect(await questions.count()).toBeGreaterThan(0);
    await questions.first().getByText('Not at all').click();
    await lines.getByRole('button', { name: 'Save who may come' }).click();
    await expect(page.getByTestId('done')).toHaveText('Who may come was saved.');
    await expect(page.getByTestId('ageLinesForm').locator('fieldset.mh-choices').first().getByLabel('Not at all')).toBeChecked();

    await page.getByTestId('editCourse').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Materials fee').fill('');
    await modal.getByLabel('Seats').fill('8');
    await modal.getByRole('button', { name: 'Save the course' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('done')).toHaveText('The course was changed.');
    await expect(page.getByTestId('materialsFee')).toHaveText('No default');
    await expect(page.getByTestId('seats')).toHaveText('8');

    await page.getByTestId('retireCourse').getByText('Retire', { exact: true }).click();
    await page.getByRole('button', { name: 'Retire it' }).click();
    await expect(page.getByTestId('done')).toHaveText('The course was retired.');
    await expect(page.getByTestId('retired')).toBeVisible();
    await expect(page.getByTestId('retireCourse')).toHaveCount(0);

    await openPage(page, '/admin/courses');
    await expect(page.getByRole('link', { name })).toHaveCount(0);
});

test('with script off, the new course form is a page of its own and works', async ({ browser, request }) => {
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Course');

    await openPage(page, '/admin/courses');
    await page.getByTestId('newCourse').click();
    await expect(page).toHaveURL(/\/admin\/courses\/new$/);
    await page.getByLabel('Name', { exact: true }).fill(name);
    await page.getByLabel('A member\'s price').fill('20');
    await page.getByLabel('A nonmember\'s price').fill('35');
    await page.getByRole('button', { name: 'Make the course' }).click();

    await expect(page.getByTestId('done')).toHaveText('The course was made.');
    await expect(page.getByTestId('memberPrice')).toHaveText(/^20\.00 /);
    await expect(page.getByTestId('nonmemberPrice')).toHaveText(/^35\.00 /);
    await context.close();
});

test('a person whose role only views events sees the courses and no way to change one', async ({ page, request }) => {
    const course = await runFixture(request, 'adminCoursesScreens', 'withTwoPrices');
    await signInAsAdmin(page, request, AS_VIEWER);

    await openPage(page, '/admin/courses');
    await expect(page.getByTestId('newCourse')).toHaveCount(0);
    await openPage(page, `/admin/courses/${course.publicId}`);
    await expect(page.getByTestId('editCourse')).toHaveCount(0);
    await expect(page.getByTestId('retireCourse')).toHaveCount(0);
    await expect(page.getByTestId('ageLinesForm')).toHaveCount(0);
    await expect(page.getByTestId('nonmemberPrice')).toHaveText(/^35\.00 /);
});
