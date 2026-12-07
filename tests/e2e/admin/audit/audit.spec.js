// The audit trail's screen (docs/design.md AUD-7, ADM-1), driven as an admin does: a built-in view opened
// from Views names itself on the button.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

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

test('a built-in view opens from Views and names itself on the button', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/audit' });
    const views = page.getByTestId('views');

    await views.locator('summary').click();
    await views.getByRole('link', { name: 'Sign-ins' }).click();

    await expect(page).toHaveURL(/type=signIn/);
    await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Sign-ins');
    await expect(page.getByTestId('pill-type').locator('summary')).toHaveText('Entry type: Sign-in');
});
