// Canceling a membership (docs/design.md MEM-9, POR-6), on a phone: the page that cancels leads back to
// Billing with nothing done when the member keeps their membership. Nothing here moves money.

import { expect, test } from '../../helpers/watch.js';
import { openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('the cancel page leads back with nothing done when the member keeps their membership', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/membership/cancel');
    await openPortalPage(page, '/portal/membership/cancel');

    await page.getByTestId('keepMembershipLink').click();

    await expect(page).toHaveURL(/\/portal\/payments$/);
    await expect(page.getByTestId('cancelMembershipLink')).toBeVisible();
});
