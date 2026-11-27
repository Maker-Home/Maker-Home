// An item's waitlist in the member's Store (docs/design.md SVC-10, POR-20), on a phone 360 pixels wide: a
// member in good standing opens the sample set's full item, Pallet space, whose every unit is taken, joins
// its waitlist and sees their number in line, then leaves it behind its "are you sure". Each press redraws
// the part in place, with no page load. Nothing here moves money, and the member leaves the line as they
// found it.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test.use({ viewport: { width: NARROWEST, height: 740 } });

test('a member joins the waitlist of a full item, sees their number, and leaves it', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal/store');
    await page.getByTestId('storeItems').getByRole('link', { name: /Pallet space/ }).first().click();
    const part = page.locator('#storeItemWaitlist');
    await expect(part.getByTestId('storeNoneFree')).toHaveText('Sold out');
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
    const address = page.url();

    await part.getByRole('button', { name: 'Join the waitlist' }).click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('You are on the waitlist.');
    await expect(part.getByTestId('storePosition')).toHaveText(/^You are number \d+ on the waitlist\.$/);
    expect(page.url()).toBe(address);
    await checkNoSidewaysScroll(page);

    await part.getByTestId('storeLeaveWaitlist').locator('summary').click();
    const dialog = page.getByRole('dialog', { name: 'Leave the waitlist?' });
    await expect(dialog).toContainText('You lose your place in line.');
    await dialog.getByRole('button', { name: 'Leave the waitlist' }).click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('You left the waitlist.');
    await expect(part.getByRole('button', { name: 'Join the waitlist' })).toBeVisible();
    expect(page.url()).toBe(address);
});
