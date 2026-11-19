// The instructor's card acts in place (docs/design.md POR-12, POR-21; public/assets/parts.js), tried on
// the practice class at 360 pixels, which draws the real card with made-up people and calls no API. A mark
// is set on the window before the presses, and its surviving each press proves the page was not loaded
// again. Checking in a person moves their row to Here, the row stays where it stood on the screen and
// keeps the focus, and a notice says so with the name. Late from the person's sheet closes the sheet and
// marks the row. The guests go from 3 to 1 with two presses of Fewer, the sheet staying open and
// drawing its count each time, and the row says so once it closes. Show code to sign draws the code
// panel, scrolled into view and focused. Submit attendance, confirmed in the dialog, draws the card as
// submitted. The camera kept open across a check-in is tried on the kit's live scan panel
// (portal/roster/scan.spec.js), since the practice class has no camera. Where a press takes away the
// control that was pressed (Start class, Send request of Ask to cancel, Submit attendance), the focus is
// on an element inside a part that draws something, never on the page's body, and a revealed panel's
// top stands at or below the bottom of the page's fixed header. Start class and They signed it each say
// a notice. The practice class is never read again, so the one read of a real card while a code is open
// is not tried here.

import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** What the browser keeps for the guided tour of the card, kept as taken so it does not start here. */
const CARD_TOUR = { key: 'mhTour.teachingCard', version: '1' };

/** The practice class's card. */
const CARD = '/portal/teaching/practice';

/**
 * Sign an admin in and name them instructor of an open night, so Teaching and its practice class are
 * offered to them, then open the practice class from its start, its tour kept as taken, and set the mark
 * that a load of the page would clear.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 */
async function openPractice(page, request) {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    await page.addInitScript(({ key, version }) => window.localStorage.setItem(key, version), CARD_TOUR);
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });
    await openPage(page, `${nightPath}/instructors/new?find=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();
    await expect(page.getByTestId('done')).toHaveText('Instructor added.');
    await openPage(page, CARD);
    await page.getByTestId('practiceStartOver').getByRole('button', { name: 'Start over' }).click();
    await expect(page.getByTestId('practiceBanner')).toBeVisible();
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
}

/**
 * Whether the page was loaded again since the mark was set.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<boolean>}
 */
async function notLoaded(page) {
    return page.evaluate(() => window.mhNotLoaded === true);
}

/**
 * A person's row on the card, by the name drawn in it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} name The person's name.
 * @returns {import('@playwright/test').Locator}
 */
function rowOf(page, name) {
    return page.getByTestId('rosterRow').filter({ has: page.getByTestId('rosterRowName').getByText(name, { exact: true }) });
}

/**
 * Where the focus is: whether it is on the page's body, and whether it stands inside a part that draws
 * something, a control or some text shown.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<{body: boolean, inDrawingPart: boolean}>}
 */
async function focusPlace(page) {
    return page.evaluate(() => {
        const active = document.activeElement;
        const part = active instanceof Element ? active.closest('[data-mh-part]') : null;
        const shown = (element) => element.getClientRects().length > 0;
        const draws = part !== null && (Array.from(part.querySelectorAll('button, a[href], input, select, textarea, summary')).some(shown)
            || Array.from(part.querySelectorAll('*')).some((element) => shown(element) && Array.from(element.childNodes).some((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '')));
        return { body: active === null || active === document.body, inDrawingPart: draws };
    });
}

test.describe('at 360 pixels', () => {
    test.use({ viewport: { width: NARROWEST, height: 740 } });

    test('checking in a person moves the row to Here, where it stays on the screen and keeps the focus, with no load', async ({ page, request }) => {
        await openPractice(page, request);
        const row = page.locator('#rosterRow-sample');
        await row.scrollIntoViewIfNeeded();
        const before = await row.boundingBox();

        await row.getByRole('button', { name: 'Check in Sample Person' }).click();

        await expect(page.getByTestId('notice').filter({ hasText: 'Sample Person is checked in.' })).toBeVisible();
        await expect(page.getByTestId('hereGroup').locator('#rosterRow-sample')).toBeVisible();
        const after = await page.locator('#rosterRow-sample').boundingBox();
        expect(Math.abs(after.y - before.y), 'the row stands where it stood on the screen').toBeLessThanOrEqual(2);
        expect(await page.evaluate(() => document.getElementById('rosterRow-sample').contains(document.activeElement)), 'the focus is in the row').toBe(true);
        expect(await notLoaded(page), 'no load of the page').toBe(true);
    });

    test('Late from the sheet closes it into the roster, which marks the row', async ({ page, request }) => {
        await openPractice(page, request);
        await rowOf(page, 'Sample Person').getByRole('button', { name: 'Check in Sample Person' }).click();
        await expect(page.getByTestId('hereGroup').locator('#rosterRow-sample')).toBeVisible();

        await page.locator('#rosterRow-sample').getByRole('link', { name: 'More for Sample Person' }).click();
        await page.getByTestId('modalDialog').getByRole('button', { name: 'Late' }).click();

        await expect(page.getByTestId('modalDialog')).toBeHidden();
        await expect(page.locator('#rosterRow-sample')).toContainText('Late');
        await expect(page.getByTestId('notice').filter({ hasText: 'Sample Person is marked late.' })).toBeVisible();
        expect(await notLoaded(page)).toBe(true);
    });

    test('the guests go from 3 to 1 with the sheet open, and the row says so once it closes', async ({ page, request }) => {
        await openPractice(page, request);
        await rowOf(page, 'Person with guests').getByRole('button', { name: 'Check in Person with guests' }).click();
        const row = page.locator('#rosterRow-guests');
        await expect(row).toContainText('3 guests here');

        await row.getByRole('link', { name: 'More for Person with guests' }).click();
        const sheet = page.getByTestId('modalDialog');
        await expect(sheet).toContainText('Guests here: 3 of 3');
        await sheet.getByRole('button', { name: 'Fewer guests' }).click();
        await expect(sheet, 'the sheet stays open and draws its count').toContainText('Guests here: 2 of 3');
        await sheet.getByRole('button', { name: 'Fewer guests' }).click();
        await expect(sheet).toContainText('Guests here: 1 of 3');
        await expect(sheet).toBeVisible();

        await sheet.getByRole('link', { name: 'Close' }).click();
        await expect(sheet).toBeHidden();
        await expect(page.locator('#rosterRow-guests'), 'the roster is drawn again when the sheet closes').toContainText('1 of 3 guests here');
        expect(await notLoaded(page)).toBe(true);
    });

    test('Show code to sign draws the code panel, scrolled into view and focused', async ({ page, request }) => {
        await openPractice(page, request);
        await rowOf(page, 'Person without a waiver').getByRole('button', { name: 'Check in Person without a waiver' }).click();
        await expect(page.getByTestId('waitingGroup')).toContainText('Ask them to sign it on their phone.');

        await page.getByTestId('waitingGroup').getByRole('button', { name: 'Show code to sign for Person without a waiver' }).click();

        const panel = page.locator('#signingCodePanel');
        await expect(panel).toBeInViewport();
        await expect(panel).toBeFocused();
        await expect(panel.locator('[data-testid="signingCodePanelPlace"] svg')).toHaveCount(1);
        const header = await page.locator('.mh-header').boundingBox();
        const top = await panel.boundingBox();
        expect(top.y, 'the panel stands below the fixed header').toBeGreaterThanOrEqual(header.y + header.height - 1);
        expect(await notLoaded(page)).toBe(true);
    });

    test('Start class says so, and the focus goes to a part that draws something, never the body', async ({ page, request }) => {
        await openPractice(page, request);
        await page.getByTestId('startClass').getByRole('button', { name: 'Start class' }).click();

        await expect(page.getByTestId('notice').filter({ hasText: 'Class started.' })).toBeVisible();
        await expect(page.getByTestId('startClass')).toHaveCount(0);
        const place = await focusPlace(page);
        expect(place.body, 'the focus is not on the body').toBe(false);
        expect(place.inDrawingPart, 'the focus is inside a part that draws something').toBe(true);
        expect(await notLoaded(page)).toBe(true);
    });

    test('They signed it on the sheet checks the person in and says so', async ({ page, request }) => {
        await openPractice(page, request);
        await rowOf(page, 'Person without a waiver').getByRole('button', { name: 'Check in Person without a waiver' }).click();
        await page.getByTestId('waitingGroup').getByRole('link', { name: 'More for Person without a waiver' }).click();
        await page.getByTestId('modalDialog').getByRole('button', { name: 'They signed it' }).click();

        await expect(page.getByTestId('modalDialog')).toBeHidden();
        await expect(page.getByTestId('notice').filter({ hasText: 'Person without a waiver is checked in.' })).toBeVisible();
        await expect(page.getByTestId('hereGroup')).toContainText('Person without a waiver');
        expect(await notLoaded(page)).toBe(true);
    });

    test('Send request of Ask to cancel closes the modal into the foot, and the focus is not left on the body', async ({ page, request }) => {
        await openPractice(page, request);
        await page.getByTestId('askToCancel').click();
        const dialog = page.getByTestId('modalDialog');
        await dialog.getByLabel('Reason').fill('The room is booked.');
        await dialog.getByRole('button', { name: 'Send request' }).click();

        await expect(dialog).toBeHidden();
        await expect(page.getByTestId('changeRequestPending')).toBeVisible();
        const place = await focusPlace(page);
        expect(place.body, 'the focus is not on the body').toBe(false);
        expect(place.inDrawingPart).toBe(true);
        expect(await notLoaded(page)).toBe(true);
    });

    test('Submit attendance, confirmed in the dialog, draws the card as submitted', async ({ page, request }) => {
        await openPractice(page, request);
        await page.getByTestId('submitBox').locator('summary').click();
        await page.getByTestId('modalDialog').getByRole('button', { name: 'Submit attendance and end class' }).click();

        await expect(page.getByTestId('attendanceSubmitted')).toContainText('Attendance submitted');
        await expect(page.getByTestId('notice').filter({ hasText: 'Attendance submitted' })).toBeVisible();
        await expect(page.getByTestId('scanPanelButton')).toHaveCount(0);
        await expect(page.getByTestId('submitAttendance')).toHaveCount(0);
        const place = await focusPlace(page);
        expect(place.body, 'the focus is not on the body').toBe(false);
        expect(place.inDrawingPart, 'the focus is inside a part that draws something').toBe(true);
        expect(await notLoaded(page)).toBe(true);
    });
});
