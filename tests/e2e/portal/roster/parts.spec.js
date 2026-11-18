// The roster's parts of the kit (/components/roster), on a phone with touch and on a desktop: the page
// passes axe, fits 360 pixels, carries the policy, sets one cookie and logs nothing. On a phone at 390
// pixels each row's two buttons stand side by side under the name, each at least 2.75rem high, Mark
// completed is disabled until the person is checked in, a photo is 3rem square before the name, marks
// that can no longer be changed have no button, No-show stands beside Check in, Late and Left early take
// a line of their own under the buttons, and the scan panel's button is as wide as the panel; the view is
// hidden while the panel is closed and shown while it is open, and each answer is drawn under it. On a
// desktop a row's buttons stand on the line of its name. With script off a row's button sends its form
// and comes back to the page.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { smokeTest } from '../../helpers/smoke.js';
import { expect, test } from '../../helpers/watch.js';

/** One rem, in CSS pixels. */
const REM = 16;

/** The phone the roster is looked at on, in CSS pixels. */
const PHONE = { width: 390, height: 844 };

/** A desktop, in CSS pixels. */
const DESKTOP = { width: 1280, height: 900 };

smokeTest('the roster\'s parts pass the accessibility check, fit 360 pixels, carry the policy, set one cookie and log nothing', '/components/roster');

test('on a phone a row\'s two buttons stand side by side under its name, each a thumb\'s height', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, '/components/roster');

    const row = page.getByTestId('sampleRowWaiver');
    await expect(row.getByTestId('sampleRowWaiverName')).toHaveText('A Third Person');
    await expect(row.getByText('Waiver not signed')).toBeVisible();
    await expect(row.getByTestId('sampleRowWaiverState')).toHaveText('Not checked in');
    const checkIn = await row.getByRole('button', { name: 'Check in A Third Person' }).boundingBox();
    const complete = await row.getByRole('button', { name: 'Mark completed for A Third Person' }).boundingBox();
    const name = await row.getByTestId('sampleRowWaiverName').boundingBox();

    expect(checkIn.height, 'Check in is a thumb\'s height').toBeGreaterThanOrEqual(2.75 * REM);
    expect(complete.height, 'Mark completed is a thumb\'s height').toBeGreaterThanOrEqual(2.75 * REM);
    expect(Math.abs(checkIn.y - complete.y), 'the buttons stand side by side').toBeLessThan(2);
    expect(checkIn.x, 'Check in comes first').toBeLessThan(complete.x);
    expect(checkIn.y, 'the buttons stand under the name').toBeGreaterThan(name.y + name.height);

    await expect(row.getByRole('button', { name: 'Mark completed for A Third Person' }), 'not checked in yet').toBeDisabled();

    const withPhoto = page.getByTestId('sampleRowPhoto');
    const photo = await withPhoto.getByTestId('sampleRowPhotoPhoto').boundingBox();
    const photoName = await withPhoto.getByTestId('sampleRowPhotoName').boundingBox();
    const photoCheckIn = await withPhoto.getByRole('button', { name: 'Check in A Sixth Person' }).boundingBox();
    expect(Math.round(photo.width), 'the photo is 3rem square').toBe(3 * REM);
    expect(Math.round(photo.height), 'the photo is 3rem square').toBe(3 * REM);
    expect(photoName.x, 'the name stands past the photo').toBeGreaterThan(photo.x + photo.width);
    expect(photoCheckIn.y, 'the buttons stand under the photo').toBeGreaterThan(photo.y + photo.height);
    expect(Math.round(name.x), 'without a photo the name starts where the photo would').toBe(Math.round(photo.x));
    await expect(page.getByTestId('sampleRowLockedDone').getByRole('button'), 'marks that can no longer be changed have no button').toHaveCount(0);
    await expect(page.getByTestId('sampleRowLockedAbsentState')).toHaveText('Not checked in');

    const offers = page.getByTestId('sampleRowOffersNoShow');
    const offerCheckIn = await offers.getByRole('button', { name: 'Check in A Ninth Person' }).boundingBox();
    const noShow = await offers.getByRole('button', { name: 'Mark A Ninth Person a no-show' }).boundingBox();
    expect(Math.abs(noShow.y - offerCheckIn.y), 'No-show stands beside Check in').toBeLessThan(2);
    expect(noShow.x).toBeGreaterThan(offerCheckIn.x);
    expect(noShow.height).toBeGreaterThanOrEqual(2.75 * REM);
    const absent = page.getByTestId('sampleRowNoShow');
    await expect(absent.getByTestId('sampleRowNoShowState')).toHaveText('No-show');
    await expect(absent.getByRole('button', { name: 'Check in A Tenth Person' }), 'a no-show may still arrive').toBeVisible();
    await expect(absent.getByRole('button', { name: 'Undo no-show for A Tenth Person' })).toBeVisible();

    const late = page.getByTestId('sampleRowLate');
    const undo = await late.getByRole('button', { name: 'Undo check-in for An Eleventh Person' }).boundingBox();
    const lateToggle = late.getByRole('button', { name: 'Mark An Eleventh Person late' });
    const leftToggle = late.getByRole('button', { name: 'Mark An Eleventh Person as left early' });
    await expect(lateToggle).toHaveAttribute('aria-pressed', 'true');
    await expect(leftToggle).toHaveAttribute('aria-pressed', 'false');
    const lateBox = await lateToggle.boundingBox();
    const leftBox = await leftToggle.boundingBox();
    expect(lateBox.y, 'the toggles take a line of their own under the buttons').toBeGreaterThan(undo.y + undo.height - 1);
    expect(Math.abs(lateBox.y - leftBox.y), 'the toggles stand side by side').toBeLessThan(2);
    expect(lateBox.height).toBeGreaterThanOrEqual(2.75 * REM);
    expect(leftBox.height).toBeGreaterThanOrEqual(2.75 * REM);

    const checkedIn = page.getByTestId('sampleRowCheckedIn');
    await expect(checkedIn.getByTestId('sampleRowCheckedInState')).toContainText(/Checked in \d{1,2}:\d{2} [AP]M/);
    await expect(checkedIn.getByRole('button', { name: 'Undo check-in for A Fourth Person' })).toBeVisible();
    const completed = page.getByTestId('sampleRowCompleted');
    await expect(completed.getByTestId('sampleRowCompletedState')).toContainText('Completed');
    await expect(completed.getByRole('button', { name: 'Undo completed for A Fifth Person' })).toBeVisible();
    await checkNoSidewaysScroll(page);
});

test('on a phone the scan panel\'s button is as wide as the panel, and the view shows only while it is open', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, '/components/roster');

    const closed = page.getByTestId('sampleScanClosed');
    const button = closed.getByRole('button', { name: 'Scan a code' });
    await expect(button).toHaveAttribute('aria-expanded', 'false');
    await expect(closed.getByTestId('sampleScanClosedView')).toBeHidden();
    const panel = await closed.boundingBox();
    const box = await button.boundingBox();
    expect(Math.abs(box.width - panel.width), 'the button is as wide as the panel').toBeLessThan(2);
    expect(box.height).toBeGreaterThanOrEqual(2.75 * REM);

    const open = page.getByTestId('sampleScanOpen');
    await expect(open.getByRole('button', { name: 'Scan a code' })).toHaveAttribute('aria-expanded', 'true');
    await expect(open.getByTestId('sampleScanOpenView')).toBeVisible();
    await expect(open.getByTestId('sampleScanOpenView')).toContainText('The camera\'s view');

    for (const [testId, sentence, word] of [
        ['sampleScanAccepted', 'Sample Person is checked in.', 'Accepted'],
        ['sampleScanWarning', 'Another Person was already checked in at 6:42 PM.', 'Warning'],
        ['sampleScanRefused', 'This code is too old. Ask for a new one.', 'Not accepted'],
    ]) {
        const answer = page.getByTestId(`${testId}Answer`);
        await expect(answer).toHaveAttribute('role', 'status');
        await expect(answer).toHaveText(`${word}: ${sentence}`);
        await expect(page.getByTestId(`${testId}View`), 'the view stays open for the next person').toBeVisible();
        const view = await page.getByTestId(`${testId}View`).boundingBox();
        const line = await answer.boundingBox();
        expect(line.y, 'the answer stands under the view').toBeGreaterThan(view.y + view.height - 1);
    }
});

test('on a desktop a row\'s buttons stand on the line of its name', async ({ page }) => {
    await page.setViewportSize(DESKTOP);
    await page.goto('/components/roster');
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    const row = page.getByTestId('sampleRowGuests');
    const name = await row.getByTestId('sampleRowGuestsName').boundingBox();
    const checkIn = await row.getByRole('button', { name: 'Check in Another Person' }).boundingBox();
    expect(checkIn.x, 'the buttons are on the right').toBeGreaterThan(name.x + name.width);
    expect(checkIn.y, 'on the line of the name').toBeLessThan(name.y + name.height);
    expect(checkIn.height).toBeGreaterThanOrEqual(2.75 * REM);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('a row\'s button sends its form and comes back to the page', async ({ page }) => {
        await page.goto('/components/roster');
        await page.getByTestId('sampleRowWaiting').getByRole('button', { name: 'Check in Sample Person' }).click();
        await expect(page).toHaveURL(/\/components\/roster$/);
        await page.getByTestId('sampleRowCompleted').getByRole('button', { name: 'Undo completed for A Fifth Person' }).click();
        await expect(page).toHaveURL(/\/components\/roster$/);
        await expect(page.getByTestId('sampleRoster')).toBeVisible();
    });
});
