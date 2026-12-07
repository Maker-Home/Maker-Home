// The people screens (docs/design.md ADM-1, ADM-2, MEM-14, AGE-8), on a desktop: New person is a page of
// its own whose Guardian group stands only while the date of birth makes the person under 18; the list's
// table fits its card; and two lookalikes are merged from Merge records.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('on a new person the Guardian group stands only while the date of birth makes them under 18', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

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

    test('New person is a page of its own, and Back leads back to the list', async ({ page, request }) => {
        await signInAsAdmin(page, request, AS_ADMIN);

        await openPage(page, '/admin/people');
        await page.getByTestId('newPerson').click();
        await expect(page).toHaveURL(/\/admin\/people\/new$/);
        await expect(page.getByTestId('personForm')).toBeVisible();
        await page.getByTestId('recordHead').getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/people$/);
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 360, height: 740 } });
});

for (const width of [1024, 1280]) {
    test.describe(`at ${width} pixels`, () => {
        test.use({ viewport: { width, height: 800 } });

        test('the list\'s table shrinks to fit its card and nothing scrolls sideways', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);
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

test('two lookalikes are merged from Merge records', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Twin');
    const pair = await runFixture(request, 'adminScreens', 'lookalikes', { name });

    await openPage(page, `/admin/people/${pair.kept.publicId}/merges/find?search=${name}`);
    await page.getByTestId('foundPerson').getByRole('link', { name: 'Review' }).click();
    await expect(page.getByTestId('merged')).toContainText(name);
    await openPage(page, new URL(page.url()).pathname);
    await page.getByTestId('mergeForm').getByRole('button', { name: 'Merge' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Records merged');
    await expect(page).toHaveURL(new RegExp(`/admin/people/${pair.kept.publicId}$`));
    await openPage(page, `/admin/people/${pair.kept.publicId}/merges/find?search=${name}`);
    await expect(page.getByTestId('foundPerson')).toHaveCount(0);
});
