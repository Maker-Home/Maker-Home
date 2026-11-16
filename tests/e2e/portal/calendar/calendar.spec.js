// The calendar a member sees, on a phone (docs/design.md EVT-2, POR-8): on their home, where the old address
// of the events page leads, the classes for members are listed beside what anyone can come to, each at the
// member's own price with "member price" under it, as the server answers it for their token; a private
// booking is not on it; no chip offers what no operation answers yet. The page passes the accessibility check.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, openPortalPage } from '../shell/portalPages.js';
import { signIn } from '../../admin/adminSession.js';

test('a member sees the classes for members at their own price, on their home, where the old address of the events page leads', async ({ page, request }) => {
    const made = await runFixture(request, 'publicCalendarScreens', 'calendar');
    const member = await runFixture(request, 'publicCalendarScreens', 'member', { password: PASSWORD });
    await signIn(page, member, '/portal');

    await openPortalPage(page, '/events');
    await expect(page).toHaveURL(/\/portal$/);
    const calendar = page.getByTestId('calendar');

    const members = calendar.locator(`a[href$="/events/${made.pricedMembersClass.publicId}"]`);
    await expect(members).toContainText('$10.00');
    await expect(members).toContainText('member price');
    await expect(calendar.locator(`a[href$="/events/${made.twoPriceClass.publicId}"]`)).toContainText('$20.00');
    await expect(calendar.locator(`a[href$="/events/${made.openNights[0].publicId}"]`)).toContainText('No sign-up needed');
    await expect(calendar.locator(`a[href$="/events/${made.privateBooking.publicId}"]`)).toHaveCount(0);
    await expect(calendar.getByRole('link', { name: 'Mine', exact: true })).toHaveCount(0);
    await expect(calendar.getByRole('link', { name: 'Ones I can take', exact: true })).toHaveCount(0);
});
