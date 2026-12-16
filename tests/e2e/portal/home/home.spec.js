// The member's home, on a phone and on a wide screen (docs/design.md section 12, POR-1, POR-6, POR-19):
// the calendar at the centre, a guardian's children, and for an admin the card of what waits for them.
// The home has no membership card, and a membership in good standing draws no warning at its top, at
// either width. A member with no role sees no word of the admin pages but the account menu's Developer
// group.

import { signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, chipLink } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

/** A wide screen, where the cards stand beside the calendar. */
const WIDE = { width: 1440, height: 900 };

test('a member in good standing sees no warning at the top, the calendar, and no admin card', async ({ page, request }) => {
    await signInAsPortalMember(page, request);

    await openPortalPage(page, '/portal');

    await expect(page.getByTestId('standing')).toHaveCount(0);
    await expect(page.getByTestId('calendar').getByRole('heading', { name: 'Upcoming' })).toBeVisible();
    await expect(page.getByTestId('adminCard')).toHaveCount(0);
    // The account menu's Developer group, which everyone signed in has, is the one place a link to an
    // /admin address stands (docs/design.md section 5.4).
    await expect(page.locator('a[href*="/admin"]:not([data-testid="accountDeveloper"] a)')).toHaveCount(0);
});

test('on a phone and on a wide screen the calendar stands on the home with no membership card beside it', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');

    await expect(page.getByTestId('standing')).toHaveCount(0);
    await expect(page.getByTestId('calendar').getByRole('heading', { name: 'Upcoming' })).toBeVisible();

    await page.setViewportSize(WIDE);
    await page.reload();
    await checkNoSidewaysScroll(page);
    await expect(page.getByTestId('standing')).toHaveCount(0);
    await expect(page.getByTestId('calendar').getByRole('heading', { name: 'Upcoming' })).toBeVisible();
});

test('the calendar\'s chips filter by the address and a filter with nothing offers everything again', async ({ page, request }) => {
    const empty = await runFixture(request, 'publicCalendarScreens', 'categoryWithNothing');
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');

    await (await chipLink(page.getByTestId('calendar'), empty.name)).click();

    await expect(page).toHaveURL(new RegExp(`/portal\\?category=${empty.id}$`));
    await expect(page.getByTestId('calendarEmpty')).toContainText('No results.');
    await page.getByRole('link', { name: 'Show everything' }).click();
    await expect(page).toHaveURL(`${stage.frontendUrl}/portal`);
});

test('a guardian sees their child on the home and opens the child\'s page from it', async ({ page, request }) => {
    const made = await runFixture(request, 'portalGroundScreens', 'guardianAndChild', { password: PASSWORD });
    await signIn(page, { address: made.guardianAddress }, '/portal');

    await openPortalPage(page, '/portal');
    const children = page.getByTestId('children');
    await expect(children.getByRole('link')).toHaveCount(1);
    await children.getByRole('link').first().click();

    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/portal/profile/children/`));
});
