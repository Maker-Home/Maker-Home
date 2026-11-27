// The System status page (docs/design.md ADM-17), driven as an admin does: both cards and the
// migrations under the list's bar, at 360 pixels with nothing scrolling sideways; the Waiting status set
// by the one Apply and the Steps failed view opened from Views, each redrawing the list in place; and
// Try again on a migration whose deferred steps failed, where the sample set has one, through the
// dialog that confirms it is you, to the line that says what was done.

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

test('Waiting is set by Apply and Steps failed opened from Views, each in place', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_SYSTEM_ADMIN);
    await page.goto('/admin/system');
    await page.evaluate(() => { window.notReloaded = true; });

    const bar = page.getByTestId('listBar');
    await bar.getByTestId('pill-state').locator('summary').click();
    await bar.getByLabel('Waiting', { exact: true }).check();
    await bar.getByTestId('apply').click();
    await expect(page).toHaveURL(/\/admin\/system\?state=waiting$/);
    await expect(page.getByTestId('pill-state').locator('summary')).toHaveText('Status: Waiting');

    const views = page.getByTestId('views');
    await views.locator('summary').click();
    await views.getByRole('link', { name: 'Steps failed', exact: true }).click();
    await expect(page).toHaveURL(/stepsState=failed/);
    await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Steps failed');
    expect(await page.evaluate(() => window.notReloaded)).toBe(true);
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
