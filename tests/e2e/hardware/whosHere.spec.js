// Who is in the building, on the bench (docs/design.md HW-10, HW-13, SEC-67): an admin adds a who's-here
// screen on the Hardware page and is shown its set-up code once; a second browser, with nobody signed in,
// opens the set-up page, types the code with spaces in it, and shows the screen; the bench's reader scans
// the bench member in; and their name is on the screen, by its own reading again, and on the admin's
// Who's here page. The screen's browser holds no key: nothing it can read carries one.
//
// The specs share one database, so each names what it adds with a word of its own.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { stage } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';
import { answerReauthentication, openAdminPage, ownWord, signInAsAdmin } from '../admin/adminSession.js';

/** The bench's reader's key, a development value the bench's samples make. */
const READER_KEY = 'mhk_devBenchRead_sampleReaderKeyForDevelopmentUse';

/** The code of the bench's member in good standing, a development value the bench's samples make. */
const MEMBER_CODE = 'mhc_devSampleGoodStandingCodeForDevelopmentOnly';

/** The first name of that member, as the bench's samples name them. */
const MEMBER_NAME = 'Ansel';

test('a who\'s-here screen set up in a second browser shows the member the bench lets in, and so does the admin\'s page', async ({ page, request, browser }) => {
    test.setTimeout(120_000);
    await runFixture(request, 'accessBench', 'bench');
    const admin = await signInAsAdmin(page, request);
    const name = ownWord('Ac screen ');

    await openAdminPage(page, '/admin/hardware/new');
    await page.getByLabel('Name').fill(name);
    await page.getByRole('radio', { name: 'Who\'s-here screen' }).check();
    await page.getByRole('button', { name: 'Add it' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('shownOnce')).toBeVisible();
    const code = await page.getByTestId('setUpCode').inputValue();
    expect(code).toMatch(/^mhs_[2-9A-HJKMNP-TV-Z]{12}$/);

    const screenBrowser = await browser.newContext();
    const screen = await screenBrowser.newPage();
    await openPage(screen, '/hardware/setUp');
    await expect(screen.getByRole('heading', { name: 'Set up this browser', level: 1 })).toBeVisible();
    const typed = code.slice(4).toLowerCase().replace(/(....)(?=.)/g, '$1 ');
    await screen.getByLabel('Set-up code').fill(typed);
    await screen.getByRole('button', { name: 'Set up' }).click();
    await expect(screen).toHaveURL(/\/hardware$/);
    await expect(screen.getByRole('heading', { name: 'Who\'s here', level: 1 })).toBeVisible();
    await expect(screen.getByTestId('adminNavigation')).toHaveCount(0);

    const scan = await request.post(`${stage.serverUrl}/api/v1/access/check`, {
        headers: { 'MH-Integration-Key': READER_KEY, Accept: 'application/json' },
        data: { credential: MEMBER_CODE, action: 'start' },
    });
    expect(scan.status(), 'The access check answers the bench\'s reader').toBe(200);
    expect((await scan.json()).allowed).toBe(true);

    await expect(screen.getByTestId('presenceName').filter({ hasText: MEMBER_NAME })).toHaveCount(1, { timeout: 45_000 });
    await expect(screen.getByTestId('presenceCount')).toContainText('in the building');
    await expect(screen.getByTestId('presenceUpdated')).toContainText('Updated');
    const held = await screen.evaluate(() => [document.documentElement.outerHTML, document.cookie, JSON.stringify(window.localStorage), JSON.stringify(window.sessionStorage)].join('\n'));
    expect(held).not.toContain('mhk_');
    expect(held).not.toContain(code);
    await screenBrowser.close();

    await openAdminPage(page, '/admin/presences');
    await expect(page.getByRole('heading', { name: 'Who\'s here', level: 1 })).toBeVisible();
    await expect(page.getByTestId('presence').filter({ hasText: MEMBER_NAME })).toHaveCount(1);
});
