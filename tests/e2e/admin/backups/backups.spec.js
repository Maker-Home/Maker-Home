// The status and backups screen (docs/design.md OPS-4, OPS-36), opened as an admin does: the server's
// health and the state of the backups, as the API answers them.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

test('the status and backups page shows the health and whether the backup is stale', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/backups' });

    await openPage(page, '/admin/backups');

    await expect(page.getByTestId('healthStatus')).toHaveText('working');
    await expect(page.getByTestId('filesBackup')).toBeVisible();
    await expect(page.getByTestId('stale').or(page.getByTestId('fresh'))).toBeVisible();
    await expect(page.getByRole('link', { name: 'Backups', exact: true })).toBeVisible();
});
