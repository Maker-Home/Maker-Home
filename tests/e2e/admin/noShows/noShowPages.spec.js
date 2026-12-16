// A block from registering's and a no-show appeal's pages under the record head (docs/design.md ADM-1, EVT-21,
// EVT-22; docs/codingStandards.md, Pages, "A record's page"), tried as an admin who decides blocks, pressing
// nothing that approves, declines, ends or excuses:
//  1. a block opened from the list of blocks steps through it; the head draws no Save, links to the sections
//     Block and History, and a block that waits has Approve where Save would stand and Decline in More, each
//     box opened and closed with Cancel;
//  2. an appeal opened from a block's history draws Back alone to that block, no Save, Excuse where Save would
//     stand, and End block and Decline in More.
// The stage's fixtures may make no block or no appeal, so each test is skipped where it finds none.
// The frontend's own tests hold what each press sends (tests/Feature/Admin/NoShowsScreensTest.php,
// tests/Feature/Admin/NoShowAppealScreensTest.php).

import { checkAccessibility } from '../../helpers/accessibility.js';
import { ID, idPattern } from '../../helpers/ids.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** An admin who decides blocks: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/no-shows' };

for (const width of [null, NARROWEST]) {
    test(`a block opened from the list steps through it, with its main act in the head${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        const first = page.getByTestId('blockLink').first();
        test.skip(await first.count() === 0, 'Needs a block in the list.');

        await first.click();
        await expect(page).toHaveURL(idPattern('\\/admin\\/no-shows\\/', ID, '\\?from=%2Fadmin%2Fno-shows'));
        await expect(page.getByTestId('place')).toHaveText(/^1 of \d+/);
        await expect(page.getByTestId('save')).toHaveCount(0);
        await expect(page.getByTestId('sectionLinks').getByRole('tab')).toHaveText(['Block', 'History'], { useInnerText: true });
        const approve = page.getByTestId('recordHead').locator('[data-testid="approveBlock"] > summary');
        if (await approve.count() > 0) {
            await approve.click();
            await page.getByRole('dialog').getByRole('button', { name: 'Cancel' }).click();
            await page.getByTestId('more').locator(':scope > summary').click();
            await expect(page.getByTestId('declineBlock')).toBeVisible();
            await page.getByTestId('more').locator(':scope > summary').click();
        }
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/no-shows(\?|$)/);
    });
}

test('an appeal opened from a block draws Back alone to the block, with Excuse in the head', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const first = page.getByTestId('blockLink').first();
    test.skip(await first.count() === 0, 'Needs a block in the list.');
    await first.click();
    const appealed = page.getByTestId('noShowAppealed').first();
    test.skip(await appealed.count() === 0, 'Needs an appeal that waits.');

    await appealed.click();
    await expect(page).toHaveURL(idPattern('\\/admin\\/no-shows\\/appeals\\/', ID, '\\?from=%2Fadmin%2Fno-shows%2F'));
    await expect(page.getByTestId('place')).toHaveCount(0);
    await expect(page.getByTestId('save')).toHaveCount(0);
    await expect(page.getByTestId('recordHead').getByTestId('appealExcuse').first()).toBeVisible();
    await page.getByTestId('more').locator(':scope > summary').click();
    await expect(page.getByTestId('appealDecline').first()).toBeVisible();
    await page.getByTestId('more').locator(':scope > summary').click();
    await checkAccessibility(page);

    await page.getByTestId('back').click();
    await expect(page).toHaveURL(idPattern('\\/admin\\/no-shows\\/', ID));
});
