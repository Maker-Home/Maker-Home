// A tool's age rules (docs/design.md AGE-4, PRM-13), driven as an admin does, on a desktop and at 360
// pixels: the admin adds a table saw, opens the tool's one Edit over its page, sets the under-16 line in its
// group Age rules to Not at all, its label saying who it shuts out, and saves; the Age rules card, which has
// no press of its own, is redrawn in place and says "Shut out" for that age. The dialog that confirms it is
// the admin is answered only where it appears.
//
// The specs share one database, so the tool is named with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the tools and areas: a role at manage in access alone. */
const AS_KEEPER = { fixture: 'adminHardwareScreens', method: 'admin', path: '/admin/tools' };

for (const width of [null, NARROWEST]) {
    test(`an admin shuts the table saw to anyone under 16 and the card says so${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        const admin = await signInAsAdmin(page, request, AS_KEEPER);
        const name = `${ownWord('Ab')} table saw`;
        const modal = page.getByTestId('modalDialog');

        await openPage(page, '/admin/tools');
        await page.getByRole('link', { name: 'Add tool' }).first().click();
        await expect(modal).toBeVisible();
        await modal.getByLabel('Name').fill(name);
        await modal.getByRole('button', { name: /^Add it$/ }).click();
        await expect(modal).toBeHidden();
        await page.getByTestId('placeRow').filter({ hasText: name }).getByRole('link', { name }).click();

        const card = page.getByTestId('placeAgeRules');
        await expect(card).toBeVisible();
        await page.evaluate(() => {
            window.mhNotLoaded = true;
        });
        await expect(card.getByRole('link', { name: 'Edit age rules' })).toHaveCount(0);
        await page.getByTestId('editPlace').click();
        await expect(modal).toBeVisible();
        await checkAccessibility(page);
        const under16 = modal.getByTestId('placeAgeLinesGroup').getByRole('group', { name: 'Under 16' });
        await under16.getByLabel('Not at all: shut out').check();
        await modal.getByRole('button', { name: 'Save' }).click();

        const dialog = page.getByTestId('confirmDialog');
        await expect.poll(async () => (await dialog.count()) > 0 || !(await modal.isVisible())).toBe(true);
        if ((await dialog.count()) > 0) {
            await answerReauthentication(page, admin);
        }
        await expect(modal).toBeHidden();
        await expect(card.getByTestId('ageRule').first()).toHaveText('Shut out');
        expect(await page.evaluate(() => window.mhNotLoaded === true), 'the save redraws the card in place').toBe(true);
        await checkNoSidewaysScroll(page);
    });
}
