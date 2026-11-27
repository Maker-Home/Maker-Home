// The admin screens for extra services (docs/design.md SVC-1 to SVC-12, W-20 to W-24), driven as an admin
// does, on a desktop and at 360 pixels: a service with numbered units added through the modal over the
// list, a unit added to it, the unit's page, which says it is free, and the unit retired; a service given to
// a person from their page without charge, through the recent reauthentication the API asks, then read on
// the holding's page and ended there; who holds what, filtered by the service; and a person who may not
// keep services shown no entry for them in the menu.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, menuOffers, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the services: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/services' };

/** A person who keeps the hardware alone, and may not keep services. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/tools' };

/**
 * New item with numbered units through the modal over the Services page, and one unit to it.
 *
 * @param {import('@playwright/test').Page} page The page, on the Services page.
 * @param {string} name The service's name.
 * @param {string} number The unit's number.
 * @returns {Promise<import('@playwright/test').Locator>} The service's row.
 */
async function addItemWithAUnit(page, name, number) {
    const modal = page.getByTestId('modalDialog');
    await page.getByTestId('addItem').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Members buy it themselves')).toBeChecked();
    await checkAccessibility(page);
    await modal.getByLabel('Name').fill(name);
    await modal.getByLabel('Price by the month').fill('5.00');
    await modal.getByLabel('Price by the year').fill('50.00');
    await modal.getByLabel('Currency').fill('USD');
    await modal.getByLabel('Grace, in days').fill('14');
    await modal.getByLabel('It hands out numbered units').check();
    await modal.getByRole('button', { name: 'Add the service' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`${name} was added. Add its units next.`);
    const row = page.getByTestId('itemRow').filter({ hasText: name });
    await expect(row).toContainText('$5.00 a month, or $50.00 a year');
    await expect(row).toContainText('0 of 0 free');

    await row.getByTestId('itemUnits').click();
    await expect(page.getByTestId('noUnits')).toBeVisible();
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('addUnit').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Number').fill(number);
    await modal.getByLabel('Location').fill('Rack B, top shelf');
    await checkAccessibility(page);
    await modal.getByRole('button', { name: 'Add the unit' }).click();
    await expect(modal).toBeHidden();
    // Adding a unit acts in place: the page is not loaded again, and a notice says it.
    await expect(page.getByTestId('notice').filter({ hasText: `Unit ${number} was added. It is free.` })).toBeVisible();
    await expect(page.getByTestId('unitRow').filter({ hasText: number })).toContainText('Free');
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
    return row;
}

for (const width of [null, NARROWEST]) {
    test(`an admin adds a service with a unit, reads the unit and retires it${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        const word = ownWord('Sv');
        const number = word.slice(-6);

        await addItemWithAUnit(page, `Tote ${word}`, number);
        await checkNoSidewaysScroll(page);
        await checkAccessibility(page);

        await page.getByTestId('unitRow').filter({ hasText: number }).getByRole('link', { name: number }).click();
        await expect(page.getByTestId('unitState')).toHaveText('Free');
        await checkNoSidewaysScroll(page);
        await checkAccessibility(page);
        const retire = page.getByTestId('retireUnit');
        await retire.locator('summary').click();
        await retire.getByRole('button', { name: 'Delete it' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`Unit ${number} was deleted. It is not given out again.`);
        await expect(page.getByTestId('unitRow').filter({ hasText: number })).toContainText('Deleted');
    });
}

test('a service is given to a person without charge, read on its holding and ended there', async ({ page, request }) => {
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Holder') });
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const word = ownWord('Sg');
    const name = `Tote ${word}`;
    const number = word.slice(-6);
    await addItemWithAUnit(page, name, number);

    await openPage(page, `/admin/people/${person.publicId}`);
    await page.getByTestId('recurringItems').getByTestId('giveItem').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    const choice = modal.getByTestId('assignChoice').filter({ hasText: name });
    await choice.getByLabel('$5.00 a month').check();
    await modal.getByLabel('Give the first payment without charge').check();
    await modal.getByLabel('Reason for assigning it without charge').fill('Keeps the class materials.');
    await checkAccessibility(page);
    await modal.getByRole('button', { name: 'Assign it' }).click();
    await expect(modal.getByTestId('assignWithoutCharge')).toHaveText('Given without charge');
    await modal.getByRole('button', { name: 'Confirm' }).click();
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText(`${name} was given to`);
    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText(`Their unit is ${number}, Rack B, top shelf.`);

    const held = page.getByTestId('personHolding').filter({ hasText: name });
    await expect(held).toContainText('Active');
    await held.getByRole('link', { name }).click();
    await expect(page.getByTestId('holdingReason')).toHaveText('Keeps the class materials.');
    await checkAccessibility(page);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    const end = page.getByTestId('endHolding');
    await end.locator('summary').click();
    await end.getByRole('button', { name: 'End it' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: `${name} renews no more.` })).toBeVisible();
    await expect(page.getByTestId('endHolding')).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);

    await openPage(page, '/admin/services/holdings');
    await page.getByLabel('Service').selectOption({ label: name });
    await page.getByRole('button', { name: 'Show' }).click();
    await expect(page.getByTestId('holdingRow')).toHaveCount(1);
    await expect(page.getByTestId('holdingRow')).toContainText(`${number}, Rack B, top shelf`);
    await checkAccessibility(page);
});

test('a person who may not keep services is shown no entry for them', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    expect(await menuOffers(page, 'Services')).toBe(0);
});
