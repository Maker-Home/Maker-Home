// The Store's item form (docs/design.md SVC-1, POR-20; <x-modal-page width="full">, <x-repeater>,
// public/assets/repeater.js), driven as an admin does on a desktop and at 360 pixels: New item opens in a
// modal that takes most of the screen, with the item on the left and its prices on the right; its prices
// start with one row, "+ Add price" adds one in place and puts the focus in it, Remove takes one out, and
// the item is saved with the prices left. At 360 pixels the form is one column with no sideways scroll.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the Store: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/store' };

test('New item opens wide with the item beside its prices, rows are added and removed in place, and the item is saved', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const modal = page.getByTestId('modalDialog');
    const name = ownWord('Locker');

    await page.getByTestId('addItem').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByRole('heading', { name: 'New item' })).toBeVisible();
    await checkAccessibility(page);
    const dialog = await modal.boundingBox();
    expect(dialog?.width ?? 0, 'The modal takes most of a desktop screen.').toBeGreaterThan((page.viewportSize()?.width ?? 0) * 0.8);
    const facts = await modal.getByTestId('itemFacts').boundingBox();
    const prices = await modal.getByTestId('itemPrices').boundingBox();
    expect(prices?.x ?? 0, 'The prices stand beside the item.').toBeGreaterThan((facts?.x ?? 0) + (facts?.width ?? 0) - 1);

    const rows = modal.getByTestId('priceRow');
    await expect(rows).toHaveCount(1);
    await modal.getByRole('button', { name: '+ Add price' }).click();
    await expect(rows).toHaveCount(2);
    await expect(rows.nth(1).getByLabel('Term')).toBeFocused();
    await modal.getByRole('button', { name: '+ Add price' }).click();
    await expect(rows).toHaveCount(3);
    await rows.nth(0).getByRole('button', { name: 'Remove' }).click();
    await expect(rows).toHaveCount(2);

    await modal.getByLabel('Name').fill(name);
    await rows.nth(0).getByLabel('Term').selectOption('monthly');
    await rows.nth(0).getByLabel('Amount').fill('5.00');
    await rows.nth(1).getByLabel('Term').selectOption('yearly');
    await rows.nth(1).getByLabel('Amount').fill('50.00');
    await modal.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`${name} was added.`);
    await expect(page.getByRole('heading', { name })).toBeVisible();
});

test('at 360 pixels the item form is one column with no sideways scroll, and a row added stays inside it', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await page.setViewportSize({ width: NARROWEST, height: 780 });
    const modal = page.getByTestId('modalDialog');

    await page.getByTestId('addItem').click();
    await expect(modal).toBeVisible();
    await modal.getByRole('button', { name: '+ Add price' }).click();
    await expect(modal.getByTestId('priceRow')).toHaveCount(2);
    const dialog = await modal.boundingBox();
    expect(dialog?.width ?? 0, 'On a phone the modal takes the whole width.').toBeLessThanOrEqual(NARROWEST);
    const facts = await modal.getByTestId('itemFacts').boundingBox();
    const prices = await modal.getByTestId('itemPrices').boundingBox();
    expect(prices?.y ?? 0, 'The prices stand under the item.').toBeGreaterThan(facts?.y ?? 0);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});
