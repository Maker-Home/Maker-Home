// A plan's areas and hours and an area's hours (docs/design.md MEM-3, ACC-16), driven as an admin does,
// on a desktop: the admin adds an area and a plan anyone can join, opens Edit areas over the plan's page,
// ticks the area and saves, then Edit hours, fills the row to add with Monday 09:00 to 17:00 and saves;
// each card is redrawn in place. On the area's page Edit hours sets Saturday 10:00 to 24:00, and the card
// says "Saturday 10:00 am – midnight". The join page then says the plan's areas and hours under its price.
// The dialog that confirms it is the admin is answered only where it appears.
//
// The specs share one database, so the area and the plan are named with a word of their own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/**
 * Press Save in the modal, answer the dialog that confirms it is the admin where it appears, and wait
 * for the modal to close.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {object} admin The admin, as signInAsAdmin gave them.
 */
async function save(page, admin) {
    const modal = page.getByTestId('modalDialog');
    const dialog = page.getByTestId('confirmDialog');
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect.poll(async () => (await dialog.count()) > 0 || !(await modal.isVisible())).toBe(true);
    if ((await dialog.count()) > 0) {
        await answerReauthentication(page, admin);
    }
    await expect(modal).toBeHidden();
}

test('an admin limits a plan to an area on Mondays, gives the area its hours, and the join page says the plan\'s limits', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const word = ownWord('Lim');
    const areaName = `${word} shop`;
    const planName = `${word} plan`;
    const modal = page.getByTestId('modalDialog');

    await openPage(page, '/admin/areas');
    await page.getByRole('link', { name: 'Add area' }).first().click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Name').fill(areaName);
    await modal.getByRole('button', { name: /^Add it$/ }).click();
    await expect(modal).toBeHidden();

    await openPage(page, '/admin/plans');
    await page.getByTestId('newPlan').click();
    await expect(modal).toBeVisible();
    const form = modal.getByTestId('planForm');
    await form.getByLabel('Name', { exact: true }).fill(planName);
    await form.getByLabel('Price', { exact: true }).fill('20.00');
    await form.getByLabel('Currency').fill('USD');
    await form.getByText('Every month').click();
    await form.getByLabel('People it covers').fill('1');
    await form.getByLabel('Grace period, in days').fill('14');
    await form.getByLabel('Anyone can join on it. Left off, only an admin can assign it').check();
    await form.getByRole('button', { name: 'Create the plan' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(planName);

    const areas = page.getByTestId('planAreas');
    const hours = page.getByTestId('planHours');
    await expect(areas).toContainText('Every area');
    await expect(hours).toContainText('Every hour');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    await areas.getByRole('link', { name: 'Edit areas' }).click();
    await expect(modal).toBeVisible();
    await checkAccessibility(page);
    await modal.getByLabel(areaName).check();
    await save(page, admin);
    await expect(areas.getByRole('link', { name: areaName })).toBeVisible();

    await hours.getByRole('link', { name: 'Edit hours' }).click();
    await expect(modal).toBeVisible();
    await checkAccessibility(page);
    const row = modal.getByTestId('hoursNewRow');
    await row.getByLabel('Day').selectOption({ label: 'Monday' });
    await row.getByLabel('Opens').fill('09:00');
    await row.getByLabel('Closes').fill('17:00');
    await save(page, admin);
    await expect(hours.getByTestId('hoursPeriod')).toHaveText(['Monday 9:00 am – 5:00 pm']);
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'each save redraws its card in place').toBe(true);

    await areas.getByRole('link', { name: areaName }).click();
    const card = page.getByTestId('placeHours');
    await expect(card).toContainText('Every hour');
    await card.getByRole('link', { name: 'Edit hours' }).click();
    await expect(modal).toBeVisible();
    const areaRow = modal.getByTestId('hoursNewRow');
    await areaRow.getByLabel('Day').selectOption({ label: 'Saturday' });
    await areaRow.getByLabel('Opens').fill('10:00');
    await areaRow.getByLabel('Closes').fill('24:00');
    await save(page, admin);
    await expect(card.getByTestId('hoursPeriod')).toHaveText(['Saturday 10:00 am – midnight']);

    await openPage(page, '/join');
    const offered = page.getByTestId('plan').filter({ hasText: planName });
    await expect(offered.getByTestId('planAreas')).toHaveText(`Areas: ${areaName}`);
    await expect(offered.getByTestId('planHours')).toHaveText('Hours: Monday 9:00 am – 5:00 pm');
});
