// The admin screens for mailing lists (docs/design.md MSG-3, MIG-25), driven as an admin does on the
// development site's samples, on a desktop and at 360 pixels: a computed list of the holders of a
// certification made on New mailing list, a page that is its form, which goes on to the new list's page,
// its form under the record head, with its recipients; then the list deleted from More behind its "are you
// sure" box, which redraws the head and the form in place, with no Save. Nothing is sent to any list.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the mailing lists: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/mailingLists' };

/** The certification of the samples whose holders the list follows. */
const CERTIFICATION = 'Laser cutter';

for (const width of [null, NARROWEST]) {
    test(`an admin makes a computed list of a certification's holders, sees its recipients and retires it${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        const name = `Laser holders ${ownWord('ml')}`;

        await page.getByRole('link', { name: 'New mailing list' }).click();
        const form = page.getByTestId('mailingListForm');
        await expect(form).toBeVisible();
        await expect(form.getByLabel('Computed', { exact: true })).toBeChecked();
        await expect(form.getByLabel('Open to the public')).toBeHidden();
        await checkAccessibility(page);
        await form.getByLabel('Name').fill(name);
        await form.getByLabel('Description').fill('Everyone who may use the laser cutter.');
        await form.getByLabel('The holders of one certification').check();
        await expect(form.getByLabel('Plan', { exact: true })).toBeHidden();
        await form.getByLabel('Certification', { exact: true }).selectOption({ label: CERTIFICATION });
        await checkNoSidewaysScroll(page);
        await page.getByTestId('save').click();

        await expect(page.getByRole('heading', { level: 1, name })).toBeVisible();
        await expect(page.getByTestId('mailingListForm').getByLabel('Name')).toHaveValue(name);
        await expect(page.getByTestId('mailingListPeople')).toHaveText(`The holders of one certification: ${CERTIFICATION}`);
        await expect(page.getByTestId('mailingListStatus')).toHaveText('In use');
        await expect(page.getByTestId('recipientsCount')).toContainText('recipient');
        await expect(page.getByTestId('recipientRow').first()).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.evaluate(() => {
            window.mhNotLoaded = true;
        });
        await page.getByTestId('more').click();
        await page.getByRole('button', { name: 'Delete' }).first().click();
        await expect(page.getByText(`Delete ${name}?`)).toBeVisible();
        await page.getByRole('button', { name: 'Delete' }).last().click();
        await expect(page.getByTestId('notice').filter({ hasText: 'Nothing more is sent to it.' })).toBeVisible();
        await expect(page.getByTestId('mailingListStatus')).toHaveText('Retired');
        await expect(page.getByTestId('retireMailingList')).toHaveCount(0);
        await expect(page.getByTestId('save')).toHaveCount(0);
        expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
    });
}
