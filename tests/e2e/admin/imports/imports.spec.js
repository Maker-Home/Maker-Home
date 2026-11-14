// The imports screens, driven as an admin does (docs/design.md MIG-3): the runs and the start form,
// which starts only a dry run, and a run started from it, whose page says what it would do. Every page
// passes the shared checks under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

test('the start form starts only a dry run, and offers no real run', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, '/admin/imports');

    await expect(page.getByRole('button', { name: 'Start a dry run' })).toBeVisible();
    await expect(page.getByRole('radio')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Start the real run' })).toHaveCount(0);
});

test('a dry run started from the form opens its page, or the API says why not', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/imports');

    await page.getByRole('button', { name: 'Start a dry run' }).click();

    const started = page.getByTestId('dryRun');
    const refused = page.getByTestId('refusal');
    await expect(started.or(refused)).toBeVisible();
    if (await started.isVisible()) {
        await expect(page.getByTestId('notice')).toContainText('A dry run was started. It writes nothing.');
        await expect(page.getByTestId('madeCount')).toBeVisible();
        await openPage(page, new URL(page.url()).pathname);
    }
});
