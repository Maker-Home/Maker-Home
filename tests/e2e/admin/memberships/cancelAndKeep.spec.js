// An admin cancels a member's membership for them and keeps it again (docs/design.md MEM-9), on a desktop:
// from the "are you sure" box in the More of the membership page's head, through the recent reauthentication
// the API asks of an admin; the page then says when it ends and More offers Keep membership, which the
// reauthentication, still recent, lets through at once. Keep membership acts in place (public/assets/parts.js): a mark set on
// the window before it survives, so the page was not loaded again, and a notice says what was done.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('an admin cancels a paid membership through a reauthentication, then keeps it', async ({ page, request }) => {
    const member = await runFixture(request, 'portalGroundScreens', 'member', { password: PASSWORD });
    const path = `/admin/memberships/${member.membership.publicId}`;
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path });
    await openPage(page, path);

    const more = page.getByTestId('more').locator(':scope > summary');
    await more.click();
    await page.getByTestId('cancelForm').locator('summary').click();
    const box = page.getByTestId('modalDialog');
    await expect(box).toContainText('Nothing is refunded');
    await box.getByRole('button', { name: 'Cancel membership' }).click();
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('The membership is canceled. It ends on');
    await expect(page.getByTestId('canceledWords')).toContainText('it is not charged again');
    await expect(page.getByTestId('cancelForm')).toHaveCount(0);

    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await more.click();
    await page.getByTestId('keepForm').getByRole('button', { name: 'Keep membership' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'The membership is kept. It renews as before.' })).toBeVisible();
    await expect(page.getByTestId('canceled')).toHaveCount(0);
    await expect(page.getByTestId('cancelForm')).toHaveCount(1);
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});
