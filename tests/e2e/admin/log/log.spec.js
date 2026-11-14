// The stored log's screen (docs/design.md LOG-4, SEC-59), driven as an admin does: reading it asks for
// a recent fresh proof, given on the server's proof page, which brings the admin back to the same search.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProofToRead, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

test('the log is read after a fresh proof, at the level asked for', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin' });

    await page.goto('/admin/log?level=info');
    await giveFreshProofToRead(page, admin);

    await expect(page).toHaveURL(/\/admin\/log\?level=info$/);
    await expect(page.getByTestId('logEntries')).toBeVisible();
    await expect(page.getByLabel('At this level or above')).toHaveValue('info');
    await openPage(page, '/admin/log?level=info');
});
