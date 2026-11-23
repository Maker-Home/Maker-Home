// What a class's pass opens, and who came in (docs/design.md EVT-34, EVT-37), on a phone: an admin opens
// the sample class at the bench (server/database/fixtures/ClassPassBenchFixture.php), sets a tool in the
// Access group of the class's Edit, which closes into the Access card redrawn in place; the sample pass is then
// scanned at the bench reader, as the reader sends it, and the class's Access log shows that scan, after
// the admin confirms it is them. The doors set are put back as the fixture made them, so the stage is
// left as it was found.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthenticationToRead, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The sample class the bench's pass is for. */
const CLASS = 'Sample class at the bench';

/** The sample nonmember who holds the pass. */
const HOLDER = 'Ines Sample';

/** The bench's sample pass and the sample reader's key: development values, and no secret (server/database/fixtures). */
const PASS = 'mhp_devBenchClassPassForDevelopmentOnly00000000';
const READER_KEY = 'mhk_devBenchRead_sampleReaderKeyForDevelopmentUse';

/** The area the bench reader is placed at, which the sample class names (AccessBenchFixture::READER_AREA). */
const READER_AREA = 'Main building';

/** The Edit form's save: "Save the changes", or "Save" for an event of a run while This event is chosen. */
const SAVE = /^Save( the changes)?$/;

test.use({ viewport: { width: 390, height: 844 } });

test('an admin sets a sample class\'s doors and a tool, then sees a scan of its pass in the Access log', async ({ page, request }) => {
    await runFixture(request, 'classPassBench', 'sample');
    const admin = await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, `/admin/events?search=${encodeURIComponent(CLASS)}`);
    await page.getByRole('link', { name: CLASS }).first().click();
    const eventPath = new URL(page.url()).pathname;
    const card = page.getByTestId('eventAccess');
    await expect(card.getByTestId('accessDoors')).toContainText(READER_AREA);

    await page.getByTestId('editEvent').click();
    const form = page.getByTestId('modalDialog').getByTestId('eventFactsForm');
    await expect(form).toBeVisible();
    await expect(form.getByLabel(READER_AREA)).toBeChecked();
    const tool = form.getByTestId('eventAccessTool').first();
    const toolName = (await tool.locator('.form-check-label').first().innerText()).trim();
    await tool.getByRole('checkbox', { name: toolName }).check();
    // A tool first ticked waits for an instructor; this one opens on the pass alone.
    await expect(tool.getByTestId('eventAccessToolWaits')).toBeChecked();
    await tool.getByTestId('eventAccessToolWaits').uncheck();
    await form.getByRole('button', { name: SAVE }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'The event was changed.' })).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`${eventPath}$`));
    await expect(card.getByTestId('accessTools')).toContainText(`${toolName} (on the pass alone)`);
    await checkNoSidewaysScroll(page);

    // The bench reader scans the pass, as the reader sends a scan.
    const scan = await request.post(`${stage.serverUrl}/api/v1/access/check`, {
        headers: { 'MH-Integration-Key': READER_KEY },
        data: { credential: PASS, action: 'start' },
    });
    expect(scan.ok()).toBe(true);

    await openPage(page, eventPath);
    const log = page.getByTestId('eventAccessLog');
    const show = log.getByRole('link', { name: 'Show who came in' });
    if (await show.count() > 0) {
        await show.click();
        await answerReauthenticationToRead(page, admin);
    }
    const row = page.getByTestId('eventAccessLog').getByTestId('accessLogRow').first();
    await expect(row.getByTestId('accessLogWho')).toHaveText(HOLDER);
    await expect(row.getByTestId('accessLogCredential')).toHaveText('Class pass');
    await expect(row.getByTestId('accessLogAnswer')).toHaveText('Allowed');
    await expect(page.getByTestId('eventAccessLog')).not.toContainText(PASS);
    await checkNoSidewaysScroll(page);

    // The tool is taken off again, so the class is as the fixture made it.
    await openPage(page, eventPath);
    await page.getByTestId('editEvent').click();
    const again = page.getByTestId('modalDialog').getByTestId('eventFactsForm');
    await again.getByRole('checkbox', { name: toolName }).uncheck();
    await again.getByRole('button', { name: SAVE }).click();
    await expect(page.getByTestId('eventAccess').getByTestId('accessTools')).toHaveText('None');
});
