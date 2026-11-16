// The admin screens for tools, areas and shops (docs/design.md ACC-29, ACC-12, HW-5), driven as an admin
// does, on a desktop and at 360 pixels: a shop, an area and a tool each added through the modal over its
// list; the tool taken out of service with a reason, which its row and its page show, and returned to
// service behind the "are you sure" box; the tool's page with its Hardware card and Add hardware here; and
// a person who only views them offered nothing that changes one.
//
// The specs share one database, so each names what it makes with a word of its own, starting with
// letters that sort it onto the first page of a list ordered by name.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the tools, areas and shops: a role at manage in access alone. */
const AS_KEEPER = { fixture: 'adminHardwareScreens', method: 'admin', path: '/admin/shops' };

/** The admin who only reads them: a role at view in access alone. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/tools' };

/**
 * Add one record on its list through the modal over it.
 *
 * @param {import('@playwright/test').Page} page The page, on the list.
 * @param {string} button The list's Add button.
 * @param {string} name The record's name.
 * @param {(modal: import('@playwright/test').Locator) => Promise<void>} [more] Anything else to fill in.
 */
async function add(page, button, name, more = async () => {}) {
    const modal = page.getByTestId('modalDialog');
    await page.getByRole('link', { name: button }).first().click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Name')).toBeFocused();
    await checkAccessibility(page);
    await modal.getByLabel('Name').fill(name);
    await more(modal);
    await modal.getByRole('button', { name: /^Add it$/ }).click();
    await expect(modal).toBeHidden();
}

for (const width of [null, NARROWEST]) {
    test(`a keeper adds a shop, an area and a tool, and takes the tool out of service and back${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_KEEPER);
        const word = ownWord('Aa');

        await add(page, 'Add shop', `${word} shop`);
        await expect(page.getByTestId('shopRow').filter({ hasText: `${word} shop` })).toHaveCount(1);

        await openPage(page, '/admin/areas');
        await add(page, 'Add area', `${word} door`, async (modal) => {
            await modal.getByLabel('Shop').selectOption({ label: `${word} shop` });
            await modal.getByText('Outside door').click();
        });
        await expect(page.getByTestId('placeRow').filter({ hasText: `${word} door` })).toContainText('Yes');

        await openPage(page, '/admin/tools');
        await add(page, 'Add tool', `${word} saw`, async (modal) => {
            await modal.getByLabel('Shop').selectOption({ label: `${word} shop` });
            await modal.getByLabel('Area').selectOption({ label: `${word} door` });
        });
        const row = page.getByTestId('placeRow').filter({ hasText: `${word} saw` });
        await expect(row).toContainText('In service');
        await checkNoSidewaysScroll(page);

        const modal = page.getByTestId('modalDialog');
        await row.getByRole('link', { name: 'Take out of service' }).click();
        await expect(modal).toBeVisible();
        await modal.getByLabel('Reason').fill('Blade being replaced');
        await modal.getByRole('button', { name: 'Take it out of service' }).click();
        await expect(page.getByTestId('placeStatus')).toContainText('Blade being replaced');
        await expect(page.getByTestId('placeHardware')).toContainText('No hardware is located here yet.');
        await expect(page.getByRole('link', { name: 'Add hardware here' })).toBeVisible();
        await checkAccessibility(page);

        await page.locator('summary', { hasText: 'Return to service' }).click();
        await expect(modal).toBeVisible();
        await modal.getByRole('button', { name: 'Return it' }).click();
        await expect(page.getByTestId('placeStatus')).toContainText('In service');
    });
}

test('a viewer is offered nothing that changes a tool', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    await expect(page.getByTestId('places')).toBeVisible();
    for (const testid of ['addPlace', 'editPlace', 'takeOutOfService', 'retirePlace']) {
        await expect(page.getByTestId(testid)).toHaveCount(0);
    }
    await checkAccessibility(page);
});
