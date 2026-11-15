// The admin screens for rooms and event categories (docs/design.md EVT-25, EVT-29), driven as an admin
// does, on a desktop and at 360 pixels: a room and a category each made, renamed and retired, every form
// in the modal over the list and every retire behind the "are you sure" box, with the list drawn again
// after each; a person who only views the rooms is offered nothing that changes one; and with script off
// each form is a page of its own and the box opens in place.
//
// The specs share one database, so each names what it makes with a word of its own, starting with
// letters that sort it onto the first page of a list ordered by name.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuLink, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the rooms and the categories: a role at manage in events alone. */
const AS_KEEPER = { fixture: 'adminRoomsScreens', method: 'admin' };

/** The admin who only reads the rooms: a role at view in events alone. */
const AS_VIEWER = { fixture: 'adminRoomsScreens', method: 'viewer' };

/**
 * Make, rename and retire one thing on its list, each through the modal or the box over the list.
 *
 * @param {import('@playwright/test').Page} page The page, on the list.
 * @param {{ path: string, newLabel: string, save: string, row: string, retire: string, made: string, renamed: string, retired: string, name: string, newName: string }} what The list and its words.
 */
async function makeRenameAndRetire(page, what) {
    const modal = page.getByTestId('modalDialog');

    await page.getByRole('link', { name: what.newLabel }).first().click();
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`${what.path}$`));
    await expect(modal.getByLabel('Name')).toBeFocused();
    await checkAccessibility(page);
    await modal.getByLabel('Name').fill(what.name);
    await modal.getByRole('button', { name: what.save }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('done')).toHaveText(what.made);
    const row = page.getByTestId(what.row).filter({ hasText: what.name });
    await expect(row).toHaveCount(1);

    await row.getByRole('link', { name: 'Rename' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Name')).toHaveValue(what.name);
    await modal.getByLabel('Name').fill(what.newName);
    await modal.getByRole('button', { name: 'Save the name' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('done')).toHaveText(what.renamed);
    const renamed = page.getByTestId(what.row).filter({ hasText: what.newName });
    await expect(renamed).toHaveCount(1);
    await expect(page.getByTestId(what.row).filter({ hasText: what.name })).toHaveCount(0);

    await renamed.locator('summary', { hasText: 'Retire' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByRole('heading', { name: `Retire ${what.newName}?` })).toBeVisible();
    await expect(modal.getByRole('link', { name: 'Keep it' })).toBeFocused();
    await checkAccessibility(page);
    await modal.getByRole('button', { name: what.retire }).click();
    await expect(page).toHaveURL(new RegExp(`${what.path}$`));
    await expect(page.getByTestId('done')).toHaveText(what.retired);
    await expect(page.getByTestId(what.row).filter({ hasText: what.newName })).toHaveCount(0);
}

/**
 * The words of the rooms' list.
 *
 * @returns {{ path: string, newLabel: string, save: string, row: string, retire: string, made: string, renamed: string, retired: string, name: string, newName: string }} They.
 */
function roomWords() {
    return {
        path: '/admin/rooms',
        newLabel: 'New room',
        save: 'Add the room',
        row: 'room',
        retire: 'Retire the room',
        made: 'The room was added.',
        renamed: 'The room was renamed.',
        retired: 'The room was retired. Events that name it keep its name.',
        name: ownWord('Aa room '),
        newName: ownWord('Aa room renamed '),
    };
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
        retire: 'Retire the category',
        made: 'The category was added.',
        renamed: 'The category was renamed.',
        retired: 'The category was retired. Events in it keep it.',
        name: ownWord('Aa category '),
        newName: ownWord('Aa category renamed '),
    };
}

test('a room is made, renamed and retired over its list, which the menu leads to', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_KEEPER, path: '/admin' });
    await (await menuLink(page, 'Rooms')).click();
    await expect(page).toHaveURL(/\/admin\/rooms$/);
    await openPage(page, '/admin/rooms');
    await expect(page.getByText('A room is any place an event is held')).toBeVisible();

    await makeRenameAndRetire(page, roomWords());
});

test('a category is made, renamed and retired over its list, which the menu leads to', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_KEEPER, path: '/admin' });
    await (await menuLink(page, 'Event categories')).click();
    await expect(page).toHaveURL(/\/admin\/eventCategories$/);
    await openPage(page, '/admin/eventCategories');

    await makeRenameAndRetire(page, categoryWords());
});

test('at 360 pixels a room and a category are made, renamed and retired, and no list scrolls sideways', async ({ page, request }) => {
    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await signInAsAdmin(page, request, { ...AS_KEEPER, path: '/admin/rooms' });

    await makeRenameAndRetire(page, roomWords());
    await checkNoSidewaysScroll(page);
    await page.goto('/admin/eventCategories');
    await makeRenameAndRetire(page, categoryWords());
    await checkNoSidewaysScroll(page);
});

test('a person who only views the rooms reads them and is offered nothing that changes one', async ({ page, request, newContext }) => {
    const keeper = await newContext();
    const keeperPage = await keeper.newPage();
    await signInAsAdmin(keeperPage, request, { ...AS_KEEPER, path: '/admin/rooms' });
    const name = ownWord('Aa room seen ');
    await keeperPage.getByRole('link', { name: 'New room' }).first().click();
    await keeperPage.getByTestId('modalDialog').getByLabel('Name').fill(name);
    await keeperPage.getByTestId('modalDialog').getByRole('button', { name: 'Add the room' }).click();
    await expect(keeperPage.getByTestId('done')).toHaveText('The room was added.');

    await signInAsAdmin(page, request, { ...AS_VIEWER, path: '/admin/rooms' });
    await openPage(page, '/admin/rooms');

    await expect(page.getByTestId('room').filter({ hasText: name })).toHaveCount(1);
    await expect(page.getByRole('link', { name: 'New room' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Rename' })).toHaveCount(0);
    await expect(page.getByTestId('retireRoom')).toHaveCount(0);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('each form is a page of its own and the "are you sure" box opens in place', async ({ page, request }) => {
        await signInAsAdmin(page, request, { ...AS_KEEPER, path: '/admin/rooms' });
        const name = ownWord('Aa room plain ');

        await page.getByRole('link', { name: 'New room' }).first().click();
        await expect(page).toHaveURL(/\/admin\/rooms\/new$/);
        await page.getByLabel('Name').fill(name);
        await page.getByRole('button', { name: 'Add the room' }).click();
        await expect(page).toHaveURL(/\/admin\/rooms$/);
        await expect(page.getByTestId('done')).toHaveText('The room was added.');

        const row = page.getByTestId('room').filter({ hasText: name });
        await row.getByRole('link', { name: 'Rename' }).click();
        await expect(page).toHaveURL(/\/admin\/rooms\/[A-Za-z0-9]{22,64}\/rename$/);
        await page.getByRole('link', { name: 'Cancel' }).click();
        await expect(page).toHaveURL(/\/admin\/rooms$/);

        const box = page.getByTestId('room').filter({ hasText: name }).getByTestId('retireRoom');
        await box.locator('summary').click();
        await expect(box.getByRole('button', { name: 'Retire the room' })).toBeVisible();
        await box.getByRole('button', { name: 'Retire the room' }).click();
        await expect(page.getByTestId('done')).toHaveText('The room was retired. Events that name it keep its name.');
        await expect(page.getByTestId('room').filter({ hasText: name })).toHaveCount(0);
    });
});
