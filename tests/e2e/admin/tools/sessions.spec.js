// A tool's sessions on the admin screens (docs/design.md ACC-9), driven as an admin does: the admin who
// keeps the tools sets the sample soldering station to run on only for 30 minutes through Edit's modal,
// and reads it back on the tool's page and in its form; then opens the sample laser cutter's page and
// sees it free, with its Sessions card under the Hardware card. The soldering station is set to what the
// bench's samples give it, so the stage is left as it was found.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the tools: a role at manage in access alone. */
const AS_KEEPER = { fixture: 'adminHardwareScreens', method: 'admin', path: '/admin/tools' };

/** The sample tool that runs on only (server/database/fixtures/AccessBenchFixture.php). */
const ON_ONLY_TOOL = 'Soldering station';

/** The sample tool that runs on and off. */
const ON_AND_OFF_TOOL = 'Laser cutter';

/**
 * Open a tool's page from the Tools list, going on through its pages until the tool's link is there.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} name The tool's name.
 */
async function openTool(page, name) {
    await openPage(page, '/admin/tools');
    const link = page.getByTestId('placeRow').getByRole('link', { name, exact: true }).first();
    while (await link.count() === 0) {
        await page.getByTestId('nextPage').click();
    }
    await link.click();
    await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible();
}

test('a keeper sets a tool to run on only for 30 minutes and reads it back, and sees another free with its sessions', async ({ page, request }) => {
    await runFixture(request, 'accessBench', 'bench');
    await signInAsAdmin(page, request, AS_KEEPER);

    await openTool(page, ON_ONLY_TOOL);
    const modal = page.getByTestId('modalDialog');
    await page.getByRole('link', { name: 'Edit' }).click();
    await expect(modal).toBeVisible();
    await expect(modal).toContainText('On and off: the member scans off or presses Done. On only: it switches off by itself; scanning again starts the time over.');
    await modal.getByLabel('On only').check();
    await modal.getByLabel('Time limit').fill('30');
    await checkAccessibility(page);
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('placeSession')).toHaveText('On only, 30 min');

    await page.getByRole('link', { name: 'Edit' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('On only')).toBeChecked();
    await expect(modal.getByLabel('Time limit')).toHaveValue('30');
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();

    await openTool(page, ON_AND_OFF_TOOL);
    await expect(page.getByTestId('placeInUse')).toHaveText('Free');
    await expect(page.getByTestId('placeSession')).toHaveText('On and off, up to 4 h');
    const sessions = page.getByTestId('placeSessions');
    await expect(sessions.getByRole('heading', { name: 'Sessions' })).toBeVisible();
    await expect(page.locator('[data-testid="placeHardware"] ~ [data-testid="placeSessions"]')).toHaveCount(1);
    await checkAccessibility(page);
});
