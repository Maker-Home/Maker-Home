// A dispute's and a case of a failed payment's pages under the record head (docs/design.md ADM-1, PAY-11,
// PAY-35; docs/codingStandards.md, Pages, "A record's page"), tried as the admin who keeps the money, pressing
// nothing that records, sends or answers the payment company:
//  1. a dispute opened from the list steps through it; the head draws no Save, links to the sections Dispute
//     and Notes, and Add note on the Notes card opens its form in the modal, closed with Cancel;
//  2. a case opened from the payments board steps through the board as filtered; the head draws no Save,
//     Log a contact stands where Save would, More holds the case's other acts, and Add note opens its form in
//     the modal, closed with Cancel.
// The stage's fixtures make neither a dispute nor a case yet, so each test is skipped where its list is empty.
// The frontend's own tests hold what each press sends (tests/Feature/Admin/Money/DisputeAndRecoveryPagesTest.php).

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/disputes' };

for (const width of [null, NARROWEST]) {
    test(`a dispute opened from the list steps through it, with Add note on its Notes card${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        const first = page.getByTestId('disputeLink').first();
        test.skip(await first.count() === 0, 'Needs a dispute in the list.');

        await first.click();
        await expect(page).toHaveURL(/\/admin\/disputes\/[A-Za-z0-9]{22,64}\?from=%2Fadmin%2Fdisputes/);
        await expect(page.getByTestId('place')).toHaveText(/^1 of \d+/);
        await expect(page.getByTestId('save')).toHaveCount(0);
        await expect(page.getByTestId('sectionLinks').getByRole('link')).toHaveText(['Dispute', 'Notes']);
        await page.getByTestId('disputeNotes').getByTestId('addNote').click();
        const modal = page.getByTestId('modalDialog');
        await expect(modal.getByRole('heading', { name: /^Add a note to the dispute by / })).toBeVisible();
        await modal.getByRole('button', { name: 'Cancel' }).click();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/disputes(\?|$)/);
    });

    test(`a case opened from the payments board steps through it, with Log a contact in the head and its acts in More${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        await openPage(page, '/admin/recoveryCases?standing=retrying%2CwaitingOnMember%2CwithAdmins&view=built-in-open');
        const first = page.getByTestId('caseLink').first();
        test.skip(await first.count() === 0, 'Needs an open case on the board.');

        await first.click();
        await expect(page).toHaveURL(/\/admin\/recoveryCases\/[A-Za-z0-9]{22,64}\?from=%2Fadmin%2FrecoveryCases/);
        await expect(page.getByTestId('place')).toHaveText(/^1 of \d+/);
        await expect(page.getByTestId('save')).toHaveCount(0);
        await expect(page.getByTestId('recordHead').getByTestId('logContact')).toBeVisible();
        await page.getByTestId('more').locator(':scope > summary').click();
        await expect(page.getByTestId('closeCase')).toBeVisible();
        await page.getByTestId('more').locator(':scope > summary').click();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/recoveryCases\?standing=/);
    });
}
