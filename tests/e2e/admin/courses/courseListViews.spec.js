// A view of the list of courses (docs/design.md ADM-1, REP-3), at 360 pixels, with script: the courses
// that need more instructors, saved from the Views menu by Save as new view… in its modal; the list then
// drawn at the same address with the Views button naming the view; and the view opened again from the
// menu, from the list with no filter. Export stands in the page's header. The page never scrolls sideways
// and passes the accessibility check.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test.describe('with script', () => {
    test.use({ viewport: { width: NARROWEST, height: 740 } });

    test('a view of the courses that need more instructors is saved and opens again from the Views menu', async ({ page, request }) => {
        await signInAsAdmin(page, request, AS_ADMIN);
        const name = ownWord('Needs instructors');

        await openPage(page, '/admin/courses?needsMoreInstructors=yes');
        await expect(page.getByTestId('exportForm')).toBeVisible();
        const views = page.getByTestId('views');
        await views.locator('summary').click();
        await views.getByRole('link', { name: 'Save as new view…' }).click();
        const form = page.getByTestId('modalDialog');
        await form.getByLabel('Name').fill(name);
        await form.getByRole('button', { name: 'Save' }).click();

        await expect(page).toHaveURL(/\/admin\/courses\?needsMoreInstructors=yes&view=[A-Za-z0-9]+$/);
        await expect(page.getByTestId('views').locator('summary')).toHaveText(`View: ${name}`);
        await checkNoSidewaysScroll(page);
        await checkAccessibility(page);

        await openPage(page, '/admin/courses');
        await expect(page.getByTestId('views').locator('summary')).toHaveText('Views');
        await page.getByTestId('views').locator('summary').click();
        await page.getByTestId('views').getByRole('link', { name }).click();
        await expect(page).toHaveURL(/\/admin\/courses\?needsMoreInstructors=yes&view=[A-Za-z0-9]+$/);
        await expect(page.getByTestId('views').locator('summary')).toHaveText(`View: ${name}`);
        await expect(page.getByTestId('pill-needsMoreInstructors').locator('summary')).toHaveText('Needs more instructors: Yes');
        await checkNoSidewaysScroll(page);
    });
});
