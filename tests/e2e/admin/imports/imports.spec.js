// The imports screens, driven as an admin does (docs/design.md MIG-3): the runs and the start form,
// which is a dry run unless a real one is chosen, and a run started from it. Every page passes the shared
// checks under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

test('the start form is a dry run unless a real one is chosen', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, '/admin/imports');

    await expect(page.getByRole('radio', { name: /^A dry run/ })).toBeChecked();
    await expect(page.getByRole('radio', { name: /^A real run/ })).not.toBeChecked();
});

test('a dry run started from the form opens its page, or the API says why not', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/imports');

    await page.getByRole('button', { name: 'Start the run' }).click();

    const started = page.getByTestId('dryRun');
    const refused = page.getByTestId('refusal');
    await expect(started.or(refused)).toBeVisible();
    if (await started.isVisible()) {
        await expect(page.getByTestId('notice')).toContainText('A dry run was started. It writes nothing.');
        await openPage(page, new URL(page.url()).pathname);
    }
});
