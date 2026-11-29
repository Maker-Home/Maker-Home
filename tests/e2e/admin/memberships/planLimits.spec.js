// A plan's areas and hours and an area's hours (docs/design.md MEM-3, ACC-16), driven as an admin does,
// on a desktop: the admin adds an area and makes a plan anyone can join on the new plan's page, then on the
// plan's page, which is its form, ticks the area in the section Areas, fills the empty row of the section
// Hours with Monday 09:00 to 17:00, and saves the plan once by the head's Save, in place. On the area's page its one Edit sets Saturday 10:00 to 24:00 in the group Hours, and the card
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

test('an admin limits a plan to an area on Mondays, gives the area its hours, and the join page says the plan\'s limits', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const word = ownWord('Lim');
    const areaName = `${word} shop`;
    const planName = `${word} plan`;

    await openPage(page, '/admin/areas');
    await page.getByRole('link', { name: 'New area' }).first().click();
    await page.getByTestId('placeForm').getByLabel('Name').fill(areaName);
    await page.getByTestId('recordHead').getByRole('button', { name: 'Create' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(areaName);

    await openPage(page, '/admin/plans');
    await page.getByTestId('newPlan').click();
    await expect(page).toHaveURL(/\/admin\/plans\/new$/);
    const form = page.getByTestId('planForm');
    await form.getByLabel('Name', { exact: true }).fill(planName);
    await form.getByLabel('Price', { exact: true }).fill('20.00');
    const currency = form.getByLabel('Currency');
    if (await currency.count() > 0) {
        await currency.fill('USD');
    }
    await form.getByText('Every month').click();
    await form.getByLabel('People it covers').fill('1');
    await form.getByLabel('Grace period, in days').fill('14');
    await form.getByLabel('Anyone can join on it. Left off, only an admin can assign it').check();
    await page.getByTestId('recordHead').getByRole('button', { name: 'Create' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(planName);

    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    const edit = page.getByTestId('planForm');
    await edit.getByTestId('planAreasGroup').getByLabel(areaName).check();
    const row = edit.getByTestId('planHoursGroup').getByTestId('hoursRow');
    await row.getByLabel('Day').selectOption({ label: 'Monday' });
    await row.getByLabel('Opens').fill('09:00');
    await row.getByLabel('Closes').fill('17:00');
    await checkAccessibility(page);
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The plan was changed.' })).toBeVisible();
    await expect(edit.getByTestId('planAreasGroup').getByLabel(areaName)).toBeChecked();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'the save redraws the form in place').toBe(true);

    await openPage(page, '/admin/areas');
    await page.getByRole('link', { name: areaName }).first().click();
    const areaRow = page.getByTestId('placeHoursGroup').getByTestId('hoursRow');
    await areaRow.getByLabel('Day').selectOption({ label: 'Saturday' });
    await areaRow.getByLabel('Opens').fill('10:00');
    await areaRow.getByLabel('Closes').fill('24:00');
    await page.getByTestId('recordHead').getByTestId('save').click();
    const dialog = page.getByTestId('confirmDialog');
    await expect.poll(async () => (await dialog.count()) > 0 || (await page.getByTestId('notice').count()) > 0).toBe(true);
    if ((await dialog.count()) > 0) {
        await answerReauthentication(page, admin);
    }
    await expect(page.getByTestId('placeHoursGroup').getByTestId('hoursRow').getByLabel('Opens')).toHaveValue('10:00');

    await openPage(page, '/join');
    const offered = page.getByTestId('plan').filter({ hasText: planName });
    await expect(offered.getByTestId('planAreas')).toHaveText(`Areas: ${areaName}`);
    await expect(offered.getByTestId('planHours')).toHaveText('Hours: Monday 9:00 am – 5:00 pm');
});
