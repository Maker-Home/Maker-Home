// The admin screens for agreements (docs/design.md AGR-1 to AGR-3, W-18), driven as an admin does, on a
// desktop and at 360 pixels: an agreement added through the modal over the list, with "no" chosen to the
// question whether signatures expire; a new version published with the question asked again and answered
// yes with a number of days, which the list then shows; the new version read whole, with the way back to
// the first; and a person who may not manage agreements shown no entry for them in the menu. Each modal's
// save closes into the list redrawn in place: a mark set on the window before them survives.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuOffers, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the agreements: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/agreements' };

/** A person who keeps the hardware alone, and may not manage agreements. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/tools' };

for (const width of [null, NARROWEST]) {
    test(`an admin adds an agreement, publishes a second version that expires, and reads it${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        const word = ownWord('aa');
        const name = `Waiver ${word}`;
        const modal = page.getByTestId('modalDialog');

        await page.evaluate(() => {
            window.mhNotLoaded = true;
        });
        await page.getByRole('link', { name: 'Add agreement' }).click();
        await expect(modal).toBeVisible();
        await expect(modal.getByLabel('No, a signature never expires')).toBeChecked();
        await expect(modal.getByLabel('Days a signature counts')).toBeHidden();
        await checkAccessibility(page);
        await modal.getByLabel('Name').fill(name);
        await modal.getByLabel('Key').fill(word);
        await modal.getByLabel('Text').fill('I take part at my own risk.\nI follow the rules of each shop.');
        await modal.getByRole('button', { name: 'Publish it' }).click();
        await expect(modal).toBeHidden();
        const row = page.getByTestId('agreementRow').filter({ hasText: name });
        await expect(row).toContainText('Version 1');
        await expect(row).toContainText('Never expires');
        await checkNoSidewaysScroll(page);

        await row.getByRole('link', { name: /Publish a new version/ }).click();
        await expect(modal).toBeVisible();
        await expect(modal.getByLabel('Text')).toHaveValue(/I take part at my own risk\./);
        await expect(modal.getByLabel('No, a signature never expires')).toBeChecked();
        await modal.getByLabel('Text').fill('I take part at my own risk.\nI follow the rules of each shop.\nI wear eye protection.');
        await modal.getByLabel('Yes, after a number of days').check();
        await modal.getByLabel('Days a signature counts').fill('365');
        await checkAccessibility(page);
        await modal.getByRole('button', { name: 'Publish version 2' }).click();
        await expect(modal).toBeHidden();
        await expect(page.getByTestId('notice').filter({ hasText: 'A signature now counts for 365 days.' })).toBeVisible();
        await expect(row).toContainText('Version 2');
        await expect(row).toContainText('For 365 days');
        expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);

        await row.getByRole('link', { name: 'Version 2' }).click();
        await expect(page.getByTestId('agreementVersionText')).toContainText('I wear eye protection.');
        await expect(page.getByText('This is the version people sign now.')).toBeVisible();
        await checkAccessibility(page);
        await page.getByTestId('earlierVersion').click();
        await expect(page.getByTestId('agreementVersionText')).not.toContainText('I wear eye protection.');
        await expect(page.getByText('An earlier version: people sign version 2 now.')).toBeVisible();
    });
}

test('a person who may not manage agreements is shown no entry for them', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    expect(await menuOffers(page, 'Agreements')).toBe(0);
    await openPage(page, '/admin/agreements');
    await expect(page.getByTestId('addAgreement')).toHaveCount(0);
    await expect(page.getByTestId('changeAgreement')).toHaveCount(0);
});
