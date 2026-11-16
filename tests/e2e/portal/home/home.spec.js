// The member's home, on a phone and on a wide screen (docs/design.md section 12, POR-1, POR-6): the
// membership with its plan and the last day paid for, the calendar at the centre, a
// guardian's children, and for an admin the card of what waits for them. On a phone the membership comes
// before the calendar; on a wide screen the calendar stands on the left and the cards in a column on the
// right. A member with no role sees no word of the admin pages.

import { makeAdmin, signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

/** A wide screen, where the cards stand beside the calendar. */
const WIDE = { width: 1440, height: 900 };

test('a member sees their membership, the calendar, and no admin card', async ({ page, request }) => {
    await signInAsPortalMember(page, request);

    await openPortalPage(page, '/portal');

    const membership = page.getByTestId('standing');
    await expect(membership.getByTestId('standingWords')).toHaveText('Your membership is in good standing.');
    await expect(membership).toContainText('Plan: ');
    await expect(page.getByTestId('calendar').getByRole('heading', { name: 'Coming up' })).toBeVisible();
    await expect(page.getByTestId('adminCard')).toHaveCount(0);
    await expect(page.locator('a[href*="/admin"]')).toHaveCount(0);
});

test('on a phone the membership stands above the calendar, and on a wide screen beside it', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');

    const phoneMembership = await page.getByTestId('standing').boundingBox();
    const phoneCalendar = await page.getByTestId('calendar').getByRole('heading', { name: 'Coming up' }).boundingBox();
    expect(phoneMembership.y + phoneMembership.height).toBeLessThanOrEqual(phoneCalendar.y);

    await page.setViewportSize(WIDE);
    await page.reload();
    await checkNoSidewaysScroll(page);
    const wideMembership = await page.getByTestId('standing').boundingBox();
    const wideCalendar = await page.getByTestId('calendar').getByRole('heading', { name: 'Coming up' }).boundingBox();
    expect(wideCalendar.x + wideCalendar.width).toBeLessThanOrEqual(wideMembership.x);
    expect(wideMembership.y).toBeLessThan(wideCalendar.y + wideCalendar.height);
});

test('the calendar\'s chips filter by the address and a filter with nothing offers everything again', async ({ page, request }) => {
    const empty = await runFixture(request, 'publicCalendarScreens', 'categoryWithNothing');
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');

    await page.getByTestId('calendar').getByRole('link', { name: empty.name, exact: true }).click();

    await expect(page).toHaveURL(new RegExp(`/portal\\?category=${empty.id}$`));
    await expect(page.getByTestId('calendarEmpty')).toContainText('Nothing matches.');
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

test('an admin sees the Admin card, how many things need attention, and goes from it to the admin home', async ({ page, request }) => {
    const admin = await makeAdmin(request, 'securityScreens', 'systemAdmin');
    await signIn(page, admin, '/portal');

    await openPortalPage(page, '/portal');
    const card = page.getByTestId('adminCard');
    await expect(card.getByRole('heading', { name: 'Admin' })).toBeVisible();
    await expect(card.getByTestId('adminNeeds')).toHaveText(/^(Nothing needs attention|1 thing needs attention|\d+ things need attention)$/);
    await card.getByRole('link', { name: 'Admin home' }).click();

    await expect(page).toHaveURL(`${stage.frontendUrl}/admin`);
});
