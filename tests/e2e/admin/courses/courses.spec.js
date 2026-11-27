// The admin screens for courses (docs/design.md EVT-1, EVT-5, AGE-4), on a desktop and at 360 pixels:
// a course made in the modal over the list, its page then its form, with a price left empty drawn empty
// and a price of zero drawn as zero; edited on its page, who can come among the rest of its fields, one
// row for who it is for and one for each band the server answers, saved by the head's Save, which is
// disabled until a field changes; and retired from behind the box that asks first. A person whose role
// only views events sees the courses and every field disabled, with Save disabled.
// Save and Delete redraw the course's page in place (public/assets/parts.js): a mark set on the window
// survives both, and each says what it did in the notice.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one whose role manages events, courses among them. */
const AS_ADMIN = { fixture: 'adminCoursesScreens', method: 'admin' };

/** One whose role only views events. */
const AS_VIEWER = { fixture: 'adminCoursesScreens', method: 'viewer' };

test('a course is made in the modal, it is edited with who can come, and it is retired', async ({ page, request }) => {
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
    await modal.getByLabel('Duration of a meeting, in minutes').fill('120');
    await modal.getByLabel('Seats').fill('6');
    await modal.getByRole('button', { name: 'Create the course' }).click();

    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The course was created.');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    await expect(page.getByLabel('A member\'s price')).toHaveValue('0.00');
    await expect(page.getByLabel('A nonmember\'s price')).toHaveValue('');
    await expect(page.getByLabel('Materials fee')).toHaveValue('12.50');
    await expect(page.getByLabel('Duration of a meeting, in minutes')).toHaveValue('120');
    const coursePath = new URL(page.url()).pathname;
    await openPage(page, coursePath);

    const save = page.getByTestId('save');
    await expect(save).toBeDisabled();
    await expect(page.getByTestId('discard')).toBeHidden();
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    const rows = page.getByTestId('courseWhoCanCome').locator('fieldset.mh-choices');
    expect(await rows.count()).toBeGreaterThan(1);
    await page.getByTestId('courseWhoCanCome').getByText('Members only').click();
    await expect(save).toBeEnabled();
    await expect(page.getByTestId('unsavedChanges')).toHaveText('Unsaved changes');
    await expect(page.getByTestId('sectionLinks').getByRole('link', { name: 'Details, unsaved changes' })).toBeVisible();
    await rows.nth(1).getByText('Not at all').click();
    await page.getByLabel('Materials fee').fill('');
    await page.getByLabel('Seats').fill('8');
    await checkAccessibility(page);
    await save.click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The course was changed.' })).toBeVisible();
    await expect(page.getByLabel('Materials fee')).toHaveValue('');
    await expect(page.getByLabel('Seats')).toHaveValue('8');
    await expect(page.getByTestId('courseWhoCanCome').getByRole('radio', { name: 'Members only' })).toBeChecked();
    await expect(save).toBeDisabled();

    await page.getByLabel('Seats').fill('9');
    await page.getByTestId('discard').click();
    await expect(page.getByLabel('Seats')).toHaveValue('8');
    await expect(save).toBeDisabled();

    await page.setViewportSize({ width: 390, height: 800 });
    await expect(page.getByTestId('discard')).toBeHidden();
    await page.getByLabel('Seats').fill('7');
    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('discardItem').click();
    await expect(page.getByLabel('Seats')).toHaveValue('8');
    await page.setViewportSize({ width: 1280, height: 800 });

    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('retireCourse').getByText('Delete', { exact: true }).click();
    await page.getByRole('button', { name: 'Delete' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The course was deleted.' })).toBeVisible();
    await expect(page.getByTestId('retired')).toBeVisible();
    await expect(page.getByTestId('retireCourse')).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'neither loaded the page again').toBe(true);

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
    await page.getByRole('button', { name: 'Create the course' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The course was created.');
    await expect(page.getByLabel('A member\'s price')).toHaveValue('20.00');
    await expect(page.getByLabel('A nonmember\'s price')).toHaveValue('35.00');
    await context.close();
});

test('a person whose role only views events sees the courses and no way to change one', async ({ page, request }) => {
    const course = await runFixture(request, 'adminCoursesScreens', 'withTwoPrices');
    await signInAsAdmin(page, request, AS_VIEWER);

    await openPage(page, '/admin/courses');
    await expect(page.getByTestId('newCourse')).toHaveCount(0);
    await openPage(page, `/admin/courses/${course.publicId}`);
    await expect(page.getByTestId('save')).toBeDisabled();
    await page.getByTestId('more').locator(':scope > summary').click();
    await expect(page.getByTestId('retireCourse')).toBeDisabled();
    await expect(page.getByTestId('courseWhoCanCome').locator('input').first()).toBeDisabled();
    await expect(page.getByLabel('A nonmember\'s price')).toHaveValue('35.00');
    await expect(page.getByLabel('A nonmember\'s price')).toBeDisabled();
});

test('a course offers two pricing levels, each with its name and prices, and its page lists both', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Course');

    await openPage(page, '/admin/courses');
    await page.getByTestId('newCourse').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await modal.getByLabel('Name', { exact: true }).fill(name);
    await modal.getByRole('button', { name: '+ Add pricing level' }).click();
    const rows = modal.getByTestId('pricingLevelRow');
    await expect(rows).toHaveCount(2);
    await rows.nth(0).getByLabel('Level name').fill('Regular');
    await rows.nth(0).getByLabel('A member\'s price').fill('20');
    await rows.nth(0).getByLabel('A nonmember\'s price').fill('35');
    await rows.nth(1).getByLabel('Level name').fill('VIP');
    await rows.nth(1).getByLabel('A member\'s price').fill('40');
    await rows.nth(1).getByLabel('A nonmember\'s price').fill('55');
    await rows.nth(1).getByLabel('Materials fee').fill('15');
    await modal.getByRole('button', { name: 'Create the course' }).click();

    await expect(modal).toBeHidden();
    await expect(page.getByTestId('done')).toHaveText('The course was created.');
    await expect(page.getByTestId('pricingLevelName')).toHaveText(['Regular', 'VIP']);
});
