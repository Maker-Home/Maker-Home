// The practice class on the Teaching page (docs/design.md POR-21, POR-12), for a person who teaches: an
// admin named instructor of an open night opens Teaching, where the practice class is the first row. At
// 360 pixels its card passes the checks every page owes, with no camera: the phone's first screen shows the
// summary, Scan a code and the first names; Start class, a check-in, More with Late, Mark completed and
// Submit are tried in order; the person without a waiver waits at the top, Show code to sign draws its code
// and Email the link sets the row's line, and they move to Here once the press that stands for signing is
// made, the code panel saying so. Each press acts in place, its sentence said in a notice. Submitting draws the card as submitted; the list then says so, and the
// browser keeps that it was done: the row moves to the foot of the list, dimmed, and stays a link, on that
// page and the next.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The line the browser keeps once the practice class was done (public/assets/portal/practice.js). */
const KEPT = 'mhPracticeClass';

/** What the browser keeps for the guided tour of the card, kept as taken so it does not start here. */
const CARD_TOUR = { key: 'mhTour.teachingCard', version: '1' };

/**
 * Sign an admin in and name them instructor of an open night, so Teaching is offered to them. The
 * card's guided tour is kept as taken, so it does not start by itself (tour.spec.js tests it).
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 */
async function signInTeaching(page, request) {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    await page.addInitScript(({ key, version }) => window.localStorage.setItem(key, version), CARD_TOUR);
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });
    await openPage(page, `${nightPath}/instructors/new?find=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();
    await expect(page.getByTestId('done')).toHaveText('Instructor added.');
    return night;
}

test.describe('at 360 pixels', () => {
    test.use({ viewport: { width: NARROWEST, height: 740 } });

    test('the practice card is laid out in the order an instructor works, and each step is tried in order', async ({ page, request }) => {
        await signInTeaching(page, request);
        await openPage(page, '/portal/teaching');
        await expect(page.getByTestId('practiceClass').first()).toBeVisible();

        await page.getByTestId('practiceClass').click();
        await expect(page).toHaveURL(/\/portal\/teaching\/practice$/);
        await openPage(page, '/portal/teaching/practice');

        await expect(page.getByTestId('practiceBanner')).toContainText('Practice class. These people are made up, and nothing here is saved, charged or sent.');
        const fold = page.viewportSize().height;
        for (const part of ['classSummary', 'scanPanelButton']) {
            const box = await page.getByTestId(part).boundingBox();
            expect(box.y + box.height, `${part} is on the first screen`).toBeLessThanOrEqual(fold);
        }
        await expect(page.getByTestId('notHereYetGroup')).toBeVisible();
        await expect(page.locator('video')).toHaveCount(0);
        await expect(page.getByText('ID', { exact: false })).toHaveCount(0);

        await page.getByTestId('startClass').getByRole('button', { name: 'Start class' }).click();
        await expect(page.getByTestId('teachingTimeWords')).toContainText('Started');

        const sample = page.getByTestId('notHereYetGroup').getByTestId('rosterRow').filter({ hasText: 'Sample Person' });
        await sample.getByRole('button', { name: 'Check in Sample Person' }).click();
        await expect(page.getByTestId('notice').filter({ hasText: 'Sample Person is checked in.' })).toBeVisible();
        const here = page.getByTestId('hereGroup').getByTestId('rosterRow').filter({ hasText: 'Sample Person' });
        await expect(here).toBeVisible();

        await here.getByRole('link', { name: 'More for Sample Person' }).click();
        await page.getByTestId('modalDialog').getByRole('button', { name: 'Late' }).click();
        await expect(page.getByTestId('hereGroup').getByTestId('rosterRow').filter({ hasText: 'Sample Person' })).toContainText('Late');

        await page.getByTestId('hereGroup').getByRole('button', { name: 'Mark completed for Sample Person' }).click();
        await expect(page.getByTestId('summaryCompleted')).toHaveText('1 completed');

        const unsigned = page.getByTestId('rosterRow').filter({ hasText: 'Person without a waiver' });
        await unsigned.getByRole('button', { name: 'Check in Person without a waiver' }).click();
        await expect(page.getByTestId('waitingGroup')).toContainText('Ask them to sign it on their phone.');
        await page.getByTestId('waitingGroup').getByRole('button', { name: 'Show code to sign for Person without a waiver' }).click();
        await expect(page.locator('[data-testid="signingCodePanelPlace"] svg')).toHaveCount(1);
        await expect(page.getByTestId('signingCodePanelSteps')).toContainText('For Person without a waiver only.');
        await checkNoSidewaysScroll(page);
        await page.getByTestId('waitingGroup').getByRole('link', { name: 'More for Person without a waiver' }).click();
        await expect(page.getByTestId('modalDialog')).toContainText('Send to p•••@e•••.com');
        await page.getByTestId('modalDialog').getByRole('button', { name: 'Send' }).click();
        await expect(page.getByTestId('notice').filter({ hasText: 'Link sent.' })).toBeVisible();
        await expect(page.getByTestId('waitingGroup')).toContainText('Link sent to p•••@e•••.com at');
        await page.getByTestId('waitingGroup').getByRole('link', { name: 'More for Person without a waiver' }).click();
        await page.getByTestId('modalDialog').getByRole('button', { name: 'They signed it' }).click();
        await expect(page.getByTestId('waitingGroup')).toHaveCount(0);
        await expect(page.getByTestId('hereGroup')).toContainText('Person without a waiver');
        await expect(page.getByTestId('signingCodePanelStatus')).toContainText('Person without a waiver signed and is checked in.');

        await page.getByTestId('addWalkIn').click();
        await expect(page.locator('[data-testid="codePanelPlace"] svg')).toHaveCount(1);
        await checkNoSidewaysScroll(page);

        await page.getByTestId('submitBox').locator('summary').click();
        await page.getByTestId('modalDialog').getByRole('button', { name: 'Submit attendance and end class' }).click();
        await expect(page.getByTestId('attendanceSubmitted')).toContainText('Attendance submitted');
        await expect(page.getByTestId('scanPanelButton')).toHaveCount(0);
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
    await expect(page.getByTestId('attendanceSubmitted')).toBeVisible();

    await openPage(page, '/portal/teaching');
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
