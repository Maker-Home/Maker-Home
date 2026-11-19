// The practice class on the Teaching page (docs/design.md POR-21, POR-12), for a person who teaches: an
// admin named instructor of an open night opens Teaching, where the practice class is the first row. At
// 360 pixels its card passes the checks every page owes and shows every control at once, with no camera.
// Submitting its attendance comes back to the list, which says so, and the browser then keeps that it was
// done: the row moves to the foot of the list, dimmed, and stays a link, on that page and the next.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The line the browser keeps once the practice class was done (public/assets/portal/practice.js). */
const KEPT = 'mhPracticeClass';

/**
 * Sign an admin in and name them instructor of an open night, so Teaching is offered to them.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 */
async function signInTeaching(page, request) {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });
    await openPage(page, `${nightPath}/instructors/new?find=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();
    await expect(page.getByTestId('done')).toHaveText('Instructor added.');
    return night;
}

test.describe('at 360 pixels', () => {
    test.use({ viewport: { width: NARROWEST, height: 740 } });

    test('the practice card shows every control at once, with the banner and no camera', async ({ page, request }) => {
        await signInTeaching(page, request);
        await openPage(page, '/portal/teaching');
        await expect(page.getByTestId('practiceClass').first()).toBeVisible();

        await page.getByTestId('practiceClass').click();
        await expect(page).toHaveURL(/\/portal\/teaching\/practice$/);
        await openPage(page, '/portal/teaching/practice');

        await expect(page.getByTestId('practiceBanner')).toContainText('Practice class. These people are made up, and nothing here is saved, charged or sent.');
        for (const control of ['startClass', 'scanPanelButton', 'addWalkIn', 'submitBox', 'askToMove', 'askToCancel']) {
            await expect(page.getByTestId(control).first(), `${control} is shown`).toBeVisible();
        }
        for (const control of ['rosterRowCheckIn', 'rosterRowNoShow', 'rosterRowCompletion', 'rosterRowCheckId']) {
            await expect(page.getByTestId(control).first(), `${control} is shown`).toBeVisible();
        }
        await expect(page.locator('video')).toHaveCount(0);

        await page.getByTestId('scanPanelButton').click();
        await expect(page.getByTestId('scanPanelAnswer')).toContainText('Check in anyway?');
        await page.getByTestId('scanEarly').click();
        await expect(page.getByTestId('scanPanelAnswer')).toContainText('Scan the code again to check them in.');
        await page.getByTestId('addWalkIn').click();
        await expect(page.locator('[data-testid="codePanelPlace"] svg')).toHaveCount(1);
        await checkNoSidewaysScroll(page);
    });
});

test('after practice attendance is submitted the row moves to the foot of the list, dimmed, and stays there', async ({ page, request }) => {
    const night = await signInTeaching(page, request);
    await openPage(page, '/portal/teaching');
    const list = page.locator('[data-mh-practice-list]');
    await expect(list.locator('> *').first()).toHaveAttribute('data-testid', 'practiceClass');
    await expect(page.getByTestId('practiceClass')).not.toHaveClass(/opacity-50/);
    expect(await page.evaluate((key) => window.localStorage.getItem(key), KEPT)).toBeNull();

    await openPage(page, '/portal/teaching/practice');
    await page.getByTestId('submitBox').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Submit attendance and end class' }).click();

    await expect(page).toHaveURL(/\/portal\/teaching$/);
    await expect(page.getByTestId('practiceDone')).toHaveText('Practice attendance submitted. Nothing was saved.');
    expect(await page.evaluate((key) => window.localStorage.getItem(key), KEPT)).not.toBeNull();
    await expect(list.locator('> *').last()).toHaveAttribute('data-testid', 'practiceClass');
    await expect(page.getByTestId('practiceClass')).toHaveClass(/opacity-50/);
    await expect(list).toContainText(night.title);

    await page.reload();
    await expect(page.getByTestId('practiceDone')).toHaveCount(0);
    await expect(list.locator('> *').last()).toHaveAttribute('data-testid', 'practiceClass');
    await expect(page.getByTestId('practiceClass')).toHaveClass(/opacity-50/);
    await expect(page.getByTestId('practiceClass')).toHaveAttribute('href', /\/portal\/teaching\/practice$/);
});
