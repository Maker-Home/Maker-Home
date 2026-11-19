// The stored log's screen (docs/design.md LOG-4, SEC-59, ADM-1), driven as an admin does: reading it asks
// for a recent reauthentication, given in the dialog drawn over the refused page, whose answer opens the
// same search again, with its level drawn as the Level pill of the list's bar.

import { openPage } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { answerReauthenticationToRead, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

test('the log is read after a reauthentication, at the level asked for', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin' });

    // Until the reauthentication is given the API refuses the log, and the page answers with that status under the dialog.
    expectErrorStatus(page, '/admin/log?level=info', 403);
    await page.goto('/admin/log?level=info');
    await answerReauthenticationToRead(page, admin);

    await expect(page).toHaveURL(/\/admin\/log\?level=info$/);
    await expect(page.getByTestId('logEntries')).toBeVisible();
    await expect(page.getByTestId('pill-level').locator('summary')).toHaveText('Level: Info and above');
    await expect(page.getByRole('radio', { name: 'Info and above', exact: true })).toBeChecked();
    await openPage(page, '/admin/log?level=info');
});
