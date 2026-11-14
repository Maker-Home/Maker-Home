// The audit trail's screen (docs/design.md AUD-7, AUD-2), driven as an admin does: the trail searched by
// the person who acted, after a change they made, and a time that is not one marked on its field.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { giveFreshProof, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

/** A whole-number setting the spec changes and puts back. */
const SETTING = 'backupStaleAfterHours';

/** The setting's value before the spec changed it, put back after it through the setting fixture. */
let before = null;

test.afterEach(async ({ request }) => {
    if (before !== null) {
        await runFixture(request, 'setting', 'set', { name: SETTING, value: Number(before) });
        before = null;
    }
});

test('a change an admin made is found in the trail by who made it', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });
    before = await page.getByLabel('New value').inputValue();
    await page.getByLabel('New value').fill(String(Number(before) + 1));
    await page.getByRole('button', { name: 'Save the value' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText(`The setting ${SETTING} is saved.`);

    await openPage(page, '/admin/audit');
    await page.getByLabel('Done by the person').fill(admin.person.publicId);
    await page.getByRole('button', { name: 'Search' }).click();

    await expect(page).toHaveURL(new RegExp(`actorPersonId=${admin.person.publicId}`));
    await expect(page.getByTestId('auditEntry').first()).toBeVisible();
    await expect(page.getByTestId('auditEntries')).toContainText('setSetting');
});

test('a time that cannot be read is marked on its field and nothing is searched', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/audit' });

    expectErrorStatus(page, '/admin/audit?to=not+a+time', 400);
    await page.goto('/admin/audit?to=not+a+time');

    await expect(page.getByTestId('auditSearch').getByText('This is not a date and time.')).toBeVisible();
    await expect(page.getByTestId('auditEntry')).toHaveCount(0);
});
