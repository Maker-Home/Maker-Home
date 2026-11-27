// The admin screens for event categories (docs/design.md EVT-29), driven as an admin does, on a desktop
// and at 360 pixels: a category made, renamed and retired, every form in the modal over the list and every
// retire behind the "are you sure" box, with the list drawn again after each; and with script off each
// form is a page of its own and the box opens in place. With script, each save and the box's Delete
// redraw the list in place (public/assets/parts.js): a mark set on the window survives them, and each says
// what it did in the notice.
//
// The specs share one database, so each names what it makes with a word of its own, starting with
// letters that sort it onto the first page of a list ordered by name.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuLink, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the categories: a role at manage in events alone. */
const AS_KEEPER = { fixture: 'adminEventCategoriesScreens', method: 'admin' };

/**
 * Make, rename and retire one thing on its list, each through the modal or the box over the list.
 *
 * @param {import('@playwright/test').Page} page The page, on the list.
 * @param {{ path: string, newLabel: string, save: string, row: string, retire: string, made: string, renamed: string, retired: string, name: string, newName: string }} what The list and its words.
 */
async function makeRenameAndRetire(page, what) {
    const modal = page.getByTestId('modalDialog');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    await page.getByRole('link', { name: what.newLabel }).first().click();
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`${what.path}$`));
    await expect(modal.getByLabel('Name')).toBeFocused();
    await checkAccessibility(page);
    await modal.getByLabel('Name').fill(what.name);
    await modal.getByRole('button', { name: what.save }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: what.made })).toBeVisible();
    const row = page.getByTestId(what.row).filter({ hasText: what.name });
    await expect(row).toHaveCount(1);

    await row.getByRole('link', { name: 'Rename' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Name')).toHaveValue(what.name);
    await modal.getByLabel('Name').fill(what.newName);
    await modal.getByRole('button', { name: 'Save the name' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: what.renamed })).toBeVisible();
    const renamed = page.getByTestId(what.row).filter({ hasText: what.newName });
    await expect(renamed).toHaveCount(1);
    await expect(page.getByTestId(what.row).filter({ hasText: what.name })).toHaveCount(0);

    await renamed.locator('summary', { hasText: 'Delete' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByRole('heading', { name: `Delete ${what.newName}?` })).toBeVisible();
    await expect(modal.getByRole('link', { name: 'Cancel' })).toBeFocused();
    await checkAccessibility(page);
    await modal.getByRole('button', { name: what.retire }).click();
    await expect(page).toHaveURL(new RegExp(`${what.path}$`));
    await expect(page.getByTestId('notice').filter({ hasText: what.retired })).toBeVisible();
    await expect(page.getByTestId(what.row).filter({ hasText: what.newName })).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no press loaded the page again').toBe(true);
}

/**
 * The words of the categories' list.
 *
 * @returns {{ path: string, newLabel: string, save: string, row: string, retire: string, made: string, renamed: string, retired: string, name: string, newName: string }} They.
 */
function categoryWords() {
    return {
        path: '/admin/eventCategories',
        newLabel: 'New category',
        save: 'Add the category',
        row: 'category',
        retire: 'Delete the category',
        made: 'The category was added.',
        renamed: 'The category was renamed.',
        retired: 'The category was deleted. Events in it keep it.',
        name: ownWord('Aa category '),
        newName: ownWord('Aa category renamed '),
    };
}

test('a category is made, renamed and retired over its list, which the menu leads to', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_KEEPER, path: '/admin' });
    await (await menuLink(page, 'Event categories')).click();
    await expect(page).toHaveURL(/\/admin\/eventCategories$/);
    await openPage(page, '/admin/eventCategories');

    await makeRenameAndRetire(page, categoryWords());
});

test('at 360 pixels a category is made, renamed and retired, and the list scrolls not sideways', async ({ page, request }) => {
    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await signInAsAdmin(page, request, { ...AS_KEEPER, path: '/admin/eventCategories' });

    await makeRenameAndRetire(page, categoryWords());
    await checkNoSidewaysScroll(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('each form is a page of its own and the "are you sure" box opens in place', async ({ page, request }) => {
        await signInAsAdmin(page, request, { ...AS_KEEPER, path: '/admin/eventCategories' });
        const name = ownWord('Aa category plain ');

        await page.getByRole('link', { name: 'New category' }).first().click();
        await expect(page).toHaveURL(/\/admin\/eventCategories\/new$/);
        await page.getByLabel('Name').fill(name);
        await page.getByRole('button', { name: 'Add the category' }).click();
        await expect(page).toHaveURL(/\/admin\/eventCategories$/);
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The category was added.');

        const row = page.getByTestId('category').filter({ hasText: name });
        await row.getByRole('link', { name: 'Rename' }).click();
        await expect(page).toHaveURL(/\/admin\/eventCategories\/[A-Za-z0-9]{22,64}\/rename$/);
        await page.getByRole('link', { name: 'Cancel' }).click();
        await expect(page).toHaveURL(/\/admin\/eventCategories$/);

        const box = page.getByTestId('category').filter({ hasText: name }).getByTestId('retireCategory');
        await box.locator('summary').click();
        await expect(box.getByRole('button', { name: 'Delete the category' })).toBeVisible();
        await box.getByRole('button', { name: 'Delete the category' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The category was deleted. Events in it keep it.');
        await expect(page.getByTestId('category').filter({ hasText: name })).toHaveCount(0);
    });
});
