// The group Documents of a course's Edit puts its documents in order (docs/design.md CNT-7), driven as an
// admin does: on the course's page, Edit opens the form in a modal, the second document's Move up moves it
// first, its own Move up is then drawn disabled, Move down puts it back, a document unticked loses its
// position and one ticked again stands last, and the save closes the modal into the page redrawn in
// place, whose card Documents lists the moved one first. With script off the positions show and the
// buttons do not.
//
// The admin and the course are made by the fixture `adminCourseDocumentsScreens`: its method `admin`, an
// admin whose role manages courses and reads documents, and its method `course`, a course carrying two
// documents, in order, each titled with the spec's own word, which answers the course and the documents'
// titles in their order.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { makeAdmin, ownWord, signIn } from '../adminSession.js';

test('an admin moves a course\'s second document up and the card lists it first', async ({ page, request }) => {
    const word = ownWord('order');
    const admin = await makeAdmin(request, 'adminCourseDocumentsScreens', 'admin');
    const made = await runFixture(request, 'adminCourseDocumentsScreens', 'course', { word });
    const [first, second] = made.titles;
    await signIn(page, admin, `/admin/courses/${made.course.publicId}`);
    const modal = page.getByTestId('modalDialog');
    const card = page.getByTestId('courseDocuments');
    await expect(card.getByTestId('carriedDocument').first()).toContainText(first);

    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('editCourse').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByText('Those marked Must be signed are signed at check-in, in this order.')).toBeVisible();
    await expect(modal.getByTestId('documentPosition').first()).toBeHidden();
    await expect(modal.getByRole('button', { name: `Move up ${first}` })).toBeDisabled();
    await expect(modal.getByRole('button', { name: `Move down ${second}` })).toBeDisabled();
    await checkAccessibility(page);

    await modal.getByRole('button', { name: `Move up ${second}` }).click();
    await expect(modal.getByRole('button', { name: `Move up ${second}` })).toBeDisabled();
    await expect(modal.getByRole('button', { name: `Move down ${second}` })).toBeFocused();
    await expect(modal.getByTestId('documentChoice').first()).toContainText(second);

    await modal.getByRole('button', { name: `Move down ${second}` }).click();
    await expect(modal.getByTestId('documentChoice').first()).toContainText(first);
    await modal.getByRole('button', { name: `Move up ${second}` }).click();

    await modal.getByRole('checkbox', { name: first }).uncheck();
    await expect(modal.getByLabel(`Position of ${first}`)).toHaveValue('');
    await expect(modal.getByRole('button', { name: `Move up ${first}` })).toBeHidden();
    await modal.getByRole('checkbox', { name: first }).check();
    await expect(modal.getByLabel(`Position of ${first}`)).toHaveValue('2');
    await expect(modal.getByRole('button', { name: `Move down ${first}` })).toBeDisabled();
    await modal.getByRole('button', { name: 'Save the course' }).click();

    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: 'The course was changed.' })).toBeVisible();
    await expect(card.getByTestId('carriedDocument').first()).toContainText(second);
    await expect(card.getByTestId('carriedDocument').nth(1)).toContainText(first);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'the save did not load the page again').toBe(true);
});

test('with script off, Edit shows each document\'s position and no buttons to move it', async ({ browser, request }) => {
    const word = ownWord('order');
    const admin = await makeAdmin(request, 'adminCourseDocumentsScreens', 'admin');
    const made = await runFixture(request, 'adminCourseDocumentsScreens', 'course', { word });
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    await signIn(page, admin, `/admin/courses/${made.course.publicId}/edit`);

    await expect(page.getByTestId('documentPosition').first()).toBeVisible();
    await expect(page.getByLabel(`Position of ${made.titles[0]}`)).toHaveValue('1');
    await expect(page.getByLabel(`Position of ${made.titles[1]}`)).toHaveValue('2');
    await expect(page.getByRole('button', { name: /^Move up/ })).toHaveCount(0);
    await context.close();
});
