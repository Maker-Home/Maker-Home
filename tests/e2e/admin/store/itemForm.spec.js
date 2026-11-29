// The Store's new item page and an item's page, which is its form (docs/design.md SVC-1, POR-20, D317;
// <x-record-head>, <x-repeater>, public/assets/repeater.js), driven as an admin does on a desktop and at 360
// pixels: New item leads to a page with Back alone and Create, its prices start with one row, "+ Add price"
// adds one in place and puts the focus in it, Remove takes one out, and Create makes the item with the
// prices left and leads to its page, where its fields stand open and Save sends a change. At 360 pixels the
// page is one column with no sideways scroll.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the Store: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/store' };

test('New item is a page, rows are added and removed in place, Create leads to the item\'s page and its Save changes it', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Cubby');

    await page.getByTestId('addItem').click();
    await expect(page.getByRole('heading', { name: 'New item' })).toBeVisible();
    await checkAccessibility(page);
    const form = page.getByTestId('itemForm');

    const rows = form.getByTestId('priceRow');
    await expect(rows).toHaveCount(1);
    await form.getByRole('button', { name: '+ Add price' }).click();
    await expect(rows).toHaveCount(2);
    await expect(rows.nth(1).getByLabel('Term')).toBeFocused();
    await form.getByRole('button', { name: '+ Add price' }).click();
    await expect(rows).toHaveCount(3);
    await rows.nth(0).getByRole('button', { name: 'Remove' }).click();
    await expect(rows).toHaveCount(2);

    await form.getByLabel('Name').fill(name);
    await rows.nth(0).getByLabel('Term').selectOption('monthly');
    await rows.nth(0).getByLabel('Amount').fill('5.00');
    await rows.nth(1).getByLabel('Term').selectOption('yearly');
    await rows.nth(1).getByLabel('Amount').fill('50.00');
    await page.getByTestId('recordHead').getByRole('button', { name: 'Create', exact: true }).click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`${name} was added.`);
    await expect(page.getByRole('heading', { name })).toBeVisible();

    await page.getByTestId('itemForm').getByLabel('Description').fill('A cubby by the door.');
    await page.getByTestId('recordHead').getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`${name} was saved.`);
});

test('at 360 pixels the new item page is one column with no sideways scroll, and a row added stays inside it', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await page.setViewportSize({ width: NARROWEST, height: 780 });

    await page.getByTestId('addItem').click();
    const form = page.getByTestId('itemForm');
    await form.getByRole('button', { name: '+ Add price' }).click();
    await expect(form.getByTestId('priceRow')).toHaveCount(2);
    const facts = await form.getByTestId('itemFacts').boundingBox();
    const prices = await form.getByTestId('itemPrices').boundingBox();
    expect(prices?.y ?? 0, 'The prices stand under the item.').toBeGreaterThan(facts?.y ?? 0);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});
