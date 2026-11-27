// Canceling a membership and keeping it (docs/design.md MEM-9, POR-6), on a phone: from the home's card,
// which the home shows on a wide screen alone while it offers nothing to keep, the member presses Manage
// membership, which opens Billing, presses Cancel membership on the membership's card there, reads on the page
// that follows the day it would end and that nothing more is charged, and cancels. Billing then says it is
// canceled and that no further charges are made. The home says the day it ends and offers Keep membership, and
// keeping it puts back "Paid through". Nothing here moves money.

import { expect, test } from '../../helpers/watch.js';
import { openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

/** A wide screen, where the home shows the membership card while it offers nothing to keep. */
const WIDE = { width: 1440, height: 900 };

test('a member cancels from the membership card on Billing and keeps it again from the home', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    const phone = page.viewportSize();
    await page.setViewportSize(WIDE);
    await openPortalPage(page, '/portal');

    await page.getByTestId('standing').getByRole('link', { name: 'Manage membership' }).click();
    await page.setViewportSize(phone);
    await openPortalPage(page, '/portal/payments');
    await expect(page.getByTestId('membershipStanding')).toHaveText('Your membership is in good standing.');
    await page.getByTestId('cancelMembershipLink').click();

    await openPortalPage(page, '/portal/membership/cancel');
    await expect(page.getByTestId('cancelLastDay')).toContainText('You will not be charged again.');
    await page.getByTestId('cancelMembershipForm').getByRole('button', { name: 'Cancel membership' }).click();

    await expect(page).toHaveURL(/\/portal\/payments$/);
    await expect(page.getByTestId('notices').getByTestId('notice')).toContainText('Your membership is canceled. It ends on');
    await expect(page.getByTestId('membershipCanceled')).toBeVisible();
    await expect(page.getByTestId('cancelMembershipLink')).toHaveCount(0);
    await expect(page.getByTestId('paymentsCanceled')).toContainText('Your membership ends on');

    await openPortalPage(page, '/portal');
    await expect(page.getByTestId('standing').getByTestId('endsOn')).toContainText('Ends on');
    await page.getByTestId('standingKeep').getByRole('button', { name: 'Keep membership' }).click();

    await expect(page).toHaveURL(/\/portal$/);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Your membership is kept. It renews as before.');
    await expect(page.getByTestId('standing').getByTestId('paidThrough')).toContainText('Paid through');
    await expect(page.getByTestId('standingKeep')).toHaveCount(0);
});

test('the cancel page leads back with nothing done when the member keeps their membership', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/membership/cancel');
    await openPortalPage(page, '/portal/membership/cancel');

    await page.getByTestId('keepMembershipLink').click();

    await expect(page).toHaveURL(/\/portal\/payments$/);
    await expect(page.getByTestId('cancelMembershipLink')).toBeVisible();
});
