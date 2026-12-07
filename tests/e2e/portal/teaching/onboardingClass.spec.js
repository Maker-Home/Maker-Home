// A class of an Onboarding course, on a phone (docs/design.md EVT-1, POR-12, MEM-22): its instructor, an
// admin who may record an ID check, checks a registered person in, and the row moves to Here with
// Onboard, in place. Onboard opens the person's page of steps with "Back to {class}" above them, and that
// link leads back to the class's page, where the row is as it was: under Here, checked in, with Onboard.
// The page does not scroll sideways at 360 pixels.
//
// The fixture `onboardingClass` of `adminEventsScreens` makes a class of an Onboarding course today, with
// one member registered and not checked in, and answers the event and the person's name.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** What the browser keeps for the guided tour of the card, kept as taken so it does not start here. */
const CARD_TOUR = { key: 'mhTour.teachingCard', version: '1' };

test.use({ viewport: { width: NARROWEST, height: 740 } });

test('an instructor checks a person in, opens Onboard, comes back, and the row is as it was', async ({ page, request }) => {
    const tour = await runFixture(request, 'adminEventsScreens', 'onboardingClass');
    const classPath = `/admin/events/${tour.event.publicId}`;
    const cardPath = `/portal/teaching/${tour.event.publicId}`;
    await page.addInitScript(({ key, version }) => window.localStorage.setItem(key, version), CARD_TOUR);
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: classPath });
    await openPage(page, `${classPath}/instructors/new?search=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Instructor added.');

    await openPage(page, cardPath);
    const row = page.getByTestId('rosterRow').filter({ has: page.getByTestId('rosterRowName').getByText(tour.person.name, { exact: true }) });
    await expect(page.getByTestId('notHereYetGroup')).toContainText(tour.person.name);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    await row.getByRole('button', { name: `Check in ${tour.person.name}` }).click();

    await expect(page.getByTestId('notice').filter({ hasText: `${tour.person.name} is checked in.` })).toBeVisible();
    await expect(page.getByTestId('hereGroup').getByTestId('rosterRowName').getByText(tour.person.name, { exact: true })).toBeVisible();
    await expect(row.getByTestId('rosterRowOnboard')).toHaveText(new RegExp(`^Onboard ${tour.person.name}$`));
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    const before = await row.getByTestId('rosterRowState').innerText();
    await checkNoSidewaysScroll(page);

    await row.getByTestId('rosterRowOnboard').click();
    await expect(page).toHaveURL(/\/portal\/onboarding\/[A-Za-z0-9]{22}\?class=/);
    const back = page.getByTestId('onboardingBackToClass');
    await expect(back).toHaveText(`Back to ${tour.event.title}`);
    await expect(page.locator('#onboardingSteps')).toBeVisible();
    await checkNoSidewaysScroll(page);

    await back.click();
    await expect(page).toHaveURL(new RegExp(`${cardPath}/meetings/[A-Za-z0-9]{22}$`));
    await expect(page.getByTestId('hereGroup').getByTestId('rosterRowName').getByText(tour.person.name, { exact: true })).toBeVisible();
    await expect(row.getByTestId('rosterRowState')).toHaveText(before);
    await expect(row.getByTestId('rosterRowOnboard')).toHaveText(new RegExp(`^Onboard ${tour.person.name}$`));
});
