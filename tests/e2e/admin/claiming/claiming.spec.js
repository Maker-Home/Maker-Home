// The admin screens for claiming (docs/design.md MIG-4, W-72), driven as an admin does, on a desktop and
// at 360 pixels: the Claiming page, a run counted first through the modal over it, which sends nothing
// and shows its counts, and a person who may not see who has claimed their record shown no entry for it
// and the refusal in plain words. The run that sends is not pressed here: it would send links to the
// people of the shared database that other specs read.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { menuLink, menuOffers, signInAsAdmin } from '../adminSession.js';

/** The admin who sends invitations: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** A person who keeps the hardware alone, and may not see claiming. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/tools' };

for (const width of [null, NARROWEST]) {
    test(`an admin counts a run of invitations, which sends nothing${width === null ? '' : ' at 360 pixels'}`, async ({ page, request }) => {
        if (width !== null) {
            await page.setViewportSize({ width, height: 800 });
        }
        await signInAsAdmin(page, request, AS_ADMIN);
        await (await menuLink(page, 'Claiming')).click();
        await expect(page.getByTestId('claimStates')).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);

        const modal = page.getByTestId('modalDialog');
        await page.getByRole('link', { name: 'Start a run' }).click();
        await expect(modal).toBeVisible();
        await expect(modal.getByLabel('Both of them')).toBeChecked();
        await checkAccessibility(page);
        await modal.getByLabel('People nobody has invited yet').check();
        await modal.getByLabel('The most to send').fill('5');
        await modal.getByRole('button', { name: 'Count first' }).click();

        const counts = page.getByTestId('claimRunCounts');
        await expect(counts).toContainText('Nothing was sent.');
        await expect(counts).toContainText('Would be sent');
        await checkAccessibility(page);
        await page.getByRole('link', { name: 'Cancel' }).click();
        await expect(page.getByTestId('claimStates')).toBeVisible();
    });
}

test('a person who may not see claiming is shown no entry and the refusal in plain words', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    expect(await menuOffers(page, 'Claiming')).toBe(0);
    expectErrorStatus(page, '/admin/claiming', 403);
    const response = await page.goto('/admin/claiming');
    expect(response.status()).toBe(403);
    await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', 'permissionMissing');
    await expect(page.getByTestId('startClaimRun')).toHaveCount(0);
});
