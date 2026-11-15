// The imports screens, driven as an admin does (docs/design.md MIG-3): the runs and the start form,
// which starts only a trial run, and a run started from it, whose page says what it would do. Every page
// passes the shared checks under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

test('the start form starts only a trial run, and offers no real run', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, '/admin/imports');

    await expect(page.getByRole('button', { name: 'Start a dry run' }).or(page.getByTestId('noSources'))).toBeVisible();
    await expect(page.getByRole('radio', { name: /real/i })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Start the real run' })).toHaveCount(0);
});

test('a trial run asked for with no import plugin in use is refused in the API\'s words', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/imports');

    // The stage has no import source in use, so the API refuses the run; a run's own page is not seeded.
    await page.getByRole('button', { name: 'Start a dry run' }).click();

    await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', 'unknownReference');
    await expect(page.getByTestId('dryRun')).toHaveCount(0);
});
