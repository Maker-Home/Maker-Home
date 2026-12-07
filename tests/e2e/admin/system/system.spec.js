// The System status page (docs/design.md ADM-17), driven as an admin does: both cards and the migrations
// at 360 pixels with nothing scrolling sideways; and Try again on a migration whose deferred steps failed,
// where the sample set has one, through the dialog that confirms it is you.

import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, openAdminPage, signInAsAdmin } from '../adminSession.js';

/** The admin this page is for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin', path: '/admin/system' };

test('the page shows both cards and the migrations, and at 360 pixels nothing scrolls sideways', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_SYSTEM_ADMIN);

    await openAdminPage(page, '/admin/system');
    await expect(page.getByTestId('database')).toBeVisible();
    await expect(page.getByTestId('server')).toBeVisible();
    await expect(page.getByTestId('migrations')).toBeVisible();

    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await page.reload();
    await checkNoSidewaysScroll(page);
    await expect(page.getByTestId('migration').first()).toBeVisible();
});

test('Try again on a migration whose steps failed asks to confirm it is you and says what was done', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_SYSTEM_ADMIN);
    await page.goto('/admin/system?stepsState=failed');
    const tryAgain = page.getByRole('button', { name: /^Try again: / }).first();
    test.skip(await tryAgain.count() === 0, 'The sample set holds no migration whose deferred steps failed.');

    await tryAgain.click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notice').or(page.getByTestId('notices').getByTestId('notice'))).toContainText('will run again in the background.');
    await expect(page).toHaveURL(/\/admin\/system\?stepsState=failed/);
});
