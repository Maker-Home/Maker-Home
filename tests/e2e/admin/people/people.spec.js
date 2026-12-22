// The people screens (docs/design.md ADM-1, ADM-2, MEM-14, AGE-8), on a desktop: New person is a page of
// its own whose Guardian group stands only while the date of birth makes the person under 18; and the
// list's table fits its card.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord } from '../adminSession.js';

test('on a new person the Guardian group stands only while the date of birth makes them under 18', async ({ page }) => {
    await openPage(page, '/admin/people/new');
    const guardian = page.getByTestId('guardianGroup');
    await expect(guardian).toBeHidden();
    const birth = page.getByTestId('personForm').locator('input[name="dateOfBirth"]');
    const young = new Date();
    young.setFullYear(young.getFullYear() - 12);
    await birth.fill(young.toISOString().slice(0, 10));
    await expect(guardian).toBeVisible();
    await expect(guardian.getByTestId('guardianLine')).toHaveText('For a person under 18. An existing person; for a new guardian, add them first, then come back.');
    const adult = new Date();
    adult.setFullYear(adult.getFullYear() - 30);
    await birth.fill(adult.toISOString().slice(0, 10));
    await expect(guardian).toBeHidden();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('New person is a page of its own, and Back leads back to the list', async ({ page }) => {
        await openPage(page, '/admin/people');
        await page.getByTestId('newPerson').click();
        await expect(page).toHaveURL(/\/admin\/people\/new$/);
        await expect(page.getByTestId('personForm')).toBeVisible();
        await page.getByTestId('recordHead').getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/people$/);
    });
});

for (const width of [1024, 1280]) {
    test.describe(`at ${width} pixels`, () => {
        test.use({ viewport: { width, height: 800 } });

        test('the list\'s table shrinks to fit its card and nothing scrolls sideways', async ({ page, request }) => {
            const name = ownWord('Fits');
            await runFixture(request, 'adminScreens', 'personNamed', { name });

            await openPage(page, `/admin/people?search=${name}`);
            await expect(page.getByTestId('people').getByRole('link', { name })).toBeVisible();
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
            const box = page.locator('.mh-table-box');
            expect(await box.evaluate(element => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1);
        });
    });
}
