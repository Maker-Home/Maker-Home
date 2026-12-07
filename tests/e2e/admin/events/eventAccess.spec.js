// What a class's pass opens, and who came in (docs/design.md EVT-34, EVT-37), on a phone: an admin opens
// the sample class at the bench (server/database/fixtures/ClassPassBenchFixture.php), adds a tool to the
// line of places its registrations also unlock, through the line's search; the sample pass is then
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

/** The Edit form's save: "Save". */
const SAVE = /^Save( the changes)?$/;

test.use({ viewport: { width: 390, height: 844 } });

test('an admin sets a sample class\'s doors and a tool, then sees a scan of its pass in the Access log', async ({ page, request }) => {
    await runFixture(request, 'classPassBench', 'sample');
    const admin = await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, `/admin/events?search=${encodeURIComponent(CLASS)}`);
    await page.getByRole('link', { name: CLASS }).first().click();
    const eventPath = new URL(page.url()).pathname;
    // The page is its form: the section Access holds the fields, saved by the head's Save.
    const form = page.getByTestId('eventFactsForm');
    await expect(form).toBeVisible();
    const places = form.getByTestId('eventAccessPlaces');
    await expect(places.getByTestId('pill').filter({ hasText: READER_AREA })).toBeVisible();
    // A tool is added through the line's search, a pill with no page load.
    await places.getByTestId('eventAccessPlacesAdd').click();
    const option = places.getByRole('listbox').locator('[data-mh-combobox-option][data-type="Tool"]').first();
    await expect(option).toBeVisible();
    const toolName = (await option.getAttribute('data-name')) || '';
    await option.click();
    await expect(places.getByTestId('pill').filter({ hasText: toolName })).toBeVisible();
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The event was changed.' })).toBeVisible();
    // A tool first added waits for an instructor; this one opens on the pass alone.
    const tool = form.getByTestId('eventAccessTool').filter({ hasText: toolName });
    await expect(tool.getByTestId('eventAccessToolWaits')).toBeChecked();
    await tool.getByTestId('eventAccessToolWaits').uncheck();
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page).toHaveURL(new RegExp(`${eventPath}$`));
    await expect(form.getByTestId('eventAccessTool').filter({ hasText: toolName }).getByTestId('eventAccessToolWaits')).not.toBeChecked();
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
    const again = page.getByTestId('eventFactsForm');
    await again.getByTestId('eventAccessPlaces').getByRole('button', { name: `Remove ${toolName}` }).click();
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(again.getByTestId('eventAccessPlaces').getByTestId('pill').filter({ hasText: toolName })).toHaveCount(0);
});
