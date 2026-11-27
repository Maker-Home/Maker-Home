// The audit trail's screen (docs/design.md AUD-7, AUD-2, ADM-1), driven as an admin does: after a change
// they made, the trail filtered on the list's bar by the person who acted, added under Add filter and sent
// by the one Apply, with the entry's changes opened from their fold; and a built-in view opened from Views.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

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
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`The setting ${SETTING} is saved.`);

    await openPage(page, '/admin/audit');
    const bar = page.getByTestId('listBar');
    await expect(bar.getByTestId('pill-type')).toBeVisible();
    await expect(bar.getByTestId('pill-from')).toBeVisible();
    await bar.getByTestId('addFilter').locator('summary').click();
    await bar.getByTestId('addFilter').getByRole('button', { name: 'Done by', exact: true }).click();
    await bar.getByLabel('Done by', { exact: true }).fill(admin.person.publicId);
    await bar.getByTestId('apply').click();

    await expect(page).toHaveURL(new RegExp(`actorPersonId=${admin.person.publicId}`));
    await expect(page.getByTestId('auditEntry').first()).toBeVisible();
    const change = page.getByTestId('auditEntry').filter({ hasText: 'Set setting' }).first();
    await expect(change).toBeVisible();

    // The entry's changes are folded under it, and open on a press.
    await expect(change.getByTestId('auditChange').first()).toBeHidden();
    await change.getByTestId('auditChanges').locator('summary').click();
    await expect(change.getByTestId('auditChange').first()).toBeVisible();
});

test('a built-in view opens from Views and names itself on the button', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/audit' });
    const views = page.getByTestId('views');

    await views.locator('summary').click();
    await views.getByRole('link', { name: 'Sign-ins' }).click();

    await expect(page).toHaveURL(/type=signIn/);
    await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Sign-ins');
    await expect(page.getByTestId('pill-type').locator('summary')).toHaveText('Entry type: Sign-in');
});
