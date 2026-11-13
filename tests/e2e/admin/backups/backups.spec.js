// The status and backups screen (docs/design.md OPS-4, OPS-36), opened as an admin does: the server's
// health and the state of the backups, as the API answers them.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsSystemAdmin } from '../settings/systemAdmin.js';

test('the status and backups page shows the health and whether the backup is stale', async ({ page, request }) => {
    await signInAsSystemAdmin(page, request, '/admin/backups');

    await openPage(page, '/admin/backups');

    await expect(page.getByTestId('healthStatus')).toHaveText('healthy');
    await expect(page.getByTestId('stale').or(page.getByTestId('fresh'))).toBeVisible();
    await expect(page.getByRole('link', { name: 'Backups', exact: true })).toBeVisible();
});
