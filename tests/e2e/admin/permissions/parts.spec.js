// The permissions component of the kit (/components/permissions), from its sample catalogues: the page passes
// axe, does not scroll sideways, carries the policy, sets one cookie and logs nothing. On the role's form the search
// narrows the Members card to People, Expand all opens every row, Advanced opens to the built-in blocks, and
// a cell's tick sets every single box under it. On a phone a row is a block: its name over its cells, which
// stand two to a line.

import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { smokeTest } from '../../helpers/smoke.js';
import { NO_STATE } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

test.use({ storageState: NO_STATE });

/** The page of the samples. */
const PAGE = '/components/permissions';

/** The phone the rows are looked at on, in CSS pixels. */
const PHONE = { width: 390, height: 844 };

/** A desktop, in CSS pixels. */
const DESKTOP = { width: 1440, height: 900 };

smokeTest('the permissions pass the accessibility check, do not scroll sideways, carry the policy, set one cookie and log nothing', PAGE);

test('the search narrows a card to the row that matches, and a card with nothing left says No match', async ({ page }) => {
    await page.setViewportSize(DESKTOP);
    await openPage(page, PAGE);

    await page.getByTestId('permsFormSearch').fill('profile fields');
    await expect(page.getByTestId('permsFormRow-profileFields')).toBeVisible();
    await expect(page.getByTestId('permsFormRow-people')).toBeHidden();
    await expect(page.getByTestId('permsFormCard-events').getByText('No match')).toBeVisible();
    await expect(page.getByTestId('permsFormCardAll-members')).toBeDisabled();

    await page.getByTestId('permsFormSearch').fill('');
    await expect(page.getByTestId('permsFormRow-people')).toBeVisible();
});

test('Expand all opens every row, and Advanced opens to the built-in blocks', async ({ page }) => {
    await page.setViewportSize(DESKTOP);
    await openPage(page, PAGE);

    await expect(page.getByTestId('permsFormBody-events')).toBeHidden();
    await page.getByTestId('permsFormExpand').click();
    for (const row of ['people', 'invoices', 'events', 'noShows']) {
        await expect(page.getByTestId(`permsFormBody-${row}`)).toBeVisible();
    }

    await expect(page.getByTestId('permsFormBuiltIn-people')).toBeHidden();
    await page.getByTestId('permsFormAdvanced').locator('summary').click();
    await expect(page.getByTestId('permsFormBuiltIn-people')).toBeVisible();
    await expect(page.getByTestId('permsFormBuiltIn-people')).toContainText('The person themselves');
    await expect(page.getByTestId('permsFormBuiltIn-registrations')).toBeVisible();
});

test('a cell\'s tick sets every single box under it, and the card\'s count follows', async ({ page }) => {
    await page.setViewportSize(DESKTOP);
    await openPage(page, PAGE);

    const count = page.getByTestId('permsFormCount-members');
    await expect(count).toHaveText('4 of 21');
    await page.getByRole('button', { name: 'People' }).first().click();
    await page.locator('#permsForm-people-create').check();
    for (const key of ['members-person-create', 'members-guardian-create', 'members-importRefresh-create', 'members-importRefresh-view']) {
        await expect(page.locator(`#permsForm-${key}`)).toBeChecked();
    }
    await expect(count).toHaveText('8 of 21');
});

test('on a phone a row is a block: its name over its cells, two to a line', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, PAGE);

    const row = page.getByTestId('permsFormRow-programs');
    const name = await row.getByRole('button', { name: 'Programs' }).boundingBox();
    const view = await page.getByTestId('permsForm-programs-view').boundingBox();
    const create = await page.getByTestId('permsForm-programs-create').boundingBox();
    const edit = await page.getByTestId('permsForm-programs-edit').boundingBox();

    expect(view.y, 'the cells stand under the name').toBeGreaterThan(name.y + name.height - 1);
    expect(Math.abs(create.y - view.y), 'two cells to a line').toBeLessThan(2);
    expect(edit.y, 'the third cell starts the next line').toBeGreaterThan(view.y + view.height - 1);
    await expect(page.getByTestId('permsForm-programs-view')).toContainText('View');
    await checkNoSidewaysScroll(page);
});
