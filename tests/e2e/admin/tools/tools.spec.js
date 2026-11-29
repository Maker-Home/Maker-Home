// The admin screens for tools and areas (docs/design.md ACC-29, ACC-12, HW-5, D284, D285), driven as an
// admin does, on a desktop and at 360 pixels: a building, an area inside it and a tool in that area each
// made on its own page from New on its list, the area drawn under the building; the tool taken out of service
// with a reason from its row, which redraws the list in place (a mark set on the window survives it), so
// its row shows the reason, and its page shows it too; returned to service behind the "are you sure" box
// in its page's More once the admin has confirmed it is them; the tool's page with its Hardware card and
// Add hardware here;
// and a person who only views them offered nothing that changes one.
//
// The specs share one database, so each names what it makes with a word of its own, starting with
// letters that sort it onto the first page of a list ordered by name.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the tools and areas: a role at manage in access alone. */
const AS_KEEPER = { fixture: 'adminHardwareScreens', method: 'admin', path: '/admin/areas' };

/** The admin who only reads them: a role at view in access alone. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/tools' };

/**
 * Make one record on its own page, from New on its list, and go back to the list.
 *
 * @param {import('@playwright/test').Page} page The page, on the list.
 * @param {string} button The list's New button.
 * @param {string} name The record's name.
 * @param {(form: import('@playwright/test').Locator) => Promise<void>} [more] Anything else to fill in.
 */
async function add(page, button, name, more = async () => {}) {
    const list = page.url();
    await page.getByRole('link', { name: button }).first().click();
    const form = page.getByTestId('placeForm');
    await expect(form).toBeVisible();
    await checkAccessibility(page);
    await form.getByLabel('Name').fill(name);
    await more(form);
    await page.getByTestId('recordHead').getByRole('button', { name: 'Create' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    await openPage(page, new URL(list).pathname);
}

for (const width of [null, NARROWEST]) {
    test(`a keeper adds a building, an area inside it and a tool, and takes the tool out of service and back${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        const admin = await signInAsAdmin(page, request, AS_KEEPER);
        const word = ownWord('Aa');

        await add(page, 'New area', `${word} building`);
        await expect(page.getByTestId('placeRow').filter({ hasText: `${word} building` })).toHaveAttribute('data-depth', '0');
        await add(page, 'New area', `${word} room`, async (form) => {
            await form.getByLabel('Inside').selectOption({ label: `${word} building` });
            await expect(form.getByText('Leave empty to use the address of the area it is inside.')).toBeVisible();
        });
        await expect(page.getByTestId('placeRow').filter({ hasText: `${word} room` })).toHaveAttribute('data-depth', '1');
        await checkNoSidewaysScroll(page);

        await openPage(page, '/admin/tools');
        await add(page, 'New tool', `${word} saw`, async (form) => {
            const area = form.getByLabel('Area');
            await area.selectOption(await area.locator('option', { hasText: `${word} room` }).getAttribute('value'));
        });
        const row = page.getByTestId('placeRow').filter({ hasText: `${word} saw` });
        await expect(row).toContainText('In service');
        await checkNoSidewaysScroll(page);

        const modal = page.getByTestId('modalDialog');
        await page.evaluate(() => {
            window.mhNotLoaded = true;
        });
        await row.getByRole('link', { name: 'Take out of service' }).click();
        await expect(modal).toBeVisible();
        await modal.getByLabel('Reason').fill('Blade being replaced');
        await modal.getByRole('button', { name: 'Take it out of service' }).click();
        await expect(modal).toBeHidden();
        await expect(row.getByTestId('placeStatus')).toContainText('Blade being replaced');
        expect(await page.evaluate(() => window.mhNotLoaded === true), 'the save comes back to the list, redrawn in place').toBe(true);
        await row.getByRole('link', { name: `${word} saw` }).click();
        await expect(page.getByTestId('placeStatus')).toContainText('Blade being replaced');
        await expect(page.getByTestId('placeHardware')).toContainText('No hardware is located here yet.');
        await expect(page.getByRole('link', { name: 'Add hardware here' })).toBeVisible();
        await checkAccessibility(page);

        await page.getByTestId('recordHead').getByTestId('more').locator('summary').click();
        await page.getByTestId('recordHead').getByText('Return to service').click();
        await expect(modal).toBeVisible();
        await modal.getByRole('button', { name: 'Return it' }).click();
        await answerReauthentication(page, admin);
        await expect(page.getByTestId('placeStatus')).toContainText('In service');
    });
}

test('a viewer is offered nothing that changes a tool', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    await expect(page.getByTestId('places')).toBeVisible();
    for (const testid of ['addPlace', 'takeOutOfService', 'retirePlace']) {
        await expect(page.getByTestId(testid).first()).toBeDisabled();
    }
    await checkAccessibility(page);
});
