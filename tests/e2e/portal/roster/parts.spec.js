// The roster's parts of the kit (/components/roster), on a phone with touch and on a desktop: the page
// passes axe, fits 360 pixels, carries the policy, sets one cookie and logs nothing. On a phone at 390
// pixels each row is the name with its short line, one button at most and More on the same line, each at
// least 2.75rem high, and no words run out of a button; a photo is 3rem square before the name; marks
// that can no longer be changed have no button and no More; a person waiting on the waiver has Show code
// to sign and More, the line saying where a link went once one was sent, and the button is drawn disabled
// without the permission; and the scan panel's button is as wide as the panel, its view hidden while the panel is
// closed and shown while it is open, and each answer drawn under it. More opens the person's sheet in the
// modal, each act a full-width button. On a desktop a row's button stands on the line of its name. With
// script off a row's button sends its form and comes back to the page.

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

test('on a phone a row is its name, one button and More on one line, each a thumb\'s height, and no words run out of a button', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, '/components/roster');

    const row = page.getByTestId('sampleRowWaiver');
    await expect(row.getByTestId('sampleRowWaiverName')).toHaveText('A Fourth Person');
    await expect(row.getByTestId('sampleRowWaiverState')).toContainText('Waiver not signed');
    const checkIn = row.getByRole('button', { name: 'Check in A Fourth Person' });
    const more = row.getByRole('link', { name: 'More for A Fourth Person' });
    const checkInBox = await checkIn.boundingBox();
    const moreBox = await more.boundingBox();
    const name = await row.getByTestId('sampleRowWaiverName').boundingBox();
    expect(checkInBox.height, 'Check in is a thumb\'s height').toBeGreaterThanOrEqual(2.75 * REM);
    expect(moreBox.height, 'More is a thumb\'s height').toBeGreaterThanOrEqual(2.75 * REM);
    expect(checkInBox.x, 'the button stands right of the name').toBeGreaterThan(name.x);
    expect(moreBox.x, 'More comes last').toBeGreaterThan(checkInBox.x);
    expect(Math.abs((checkInBox.y + checkInBox.height / 2) - (moreBox.y + moreBox.height / 2)), 'on one line').toBeLessThan(2);
    await expect(row.getByRole('button')).toHaveCount(1);

    for (const button of await page.getByTestId('sampleRoster').locator('.mh-roster__aside .btn').all()) {
        expect(await button.evaluate((element) => element.scrollWidth <= element.clientWidth + 1), 'no words run out of a button').toBe(true);
    }
    const mark = page.getByTestId('sampleRowMarkCompleted').getByRole('button', { name: 'Mark completed for A Ninth Person' });
    expect(await mark.evaluate((element) => element.scrollWidth <= element.clientWidth + 1), 'Mark completed fits its button').toBe(true);
    await expect(page.getByTestId('sampleRowCompleted').getByRole('button', { name: /Completed, for A Tenth Person/ })).toHaveAttribute('aria-pressed', 'true');

    const withPhoto = page.getByTestId('sampleRowPhoto');
    const photo = await withPhoto.getByTestId('sampleRowPhotoPhoto').boundingBox();
    const photoName = await withPhoto.getByTestId('sampleRowPhotoName').boundingBox();
    expect(Math.round(photo.width), 'the photo is 3rem square').toBe(3 * REM);
    expect(Math.round(photo.height), 'the photo is 3rem square').toBe(3 * REM);
    expect(photoName.x, 'the name stands past the photo').toBeGreaterThan(photo.x + photo.width);

    const waiting = page.getByTestId('sampleRowArrived');
    await expect(waiting).toContainText('Waiting on the waiver');
    await expect(waiting).toContainText('Ask them to sign it on their phone.');
    const signing = waiting.getByRole('button', { name: 'Show code to sign for A Third Person' });
    await expect(waiting.getByRole('button')).toHaveCount(1);
    expect((await signing.boundingBox()).height, 'Show code to sign is a thumb\'s height').toBeGreaterThanOrEqual(2.75 * REM);
    expect(await signing.evaluate((element) => element.scrollWidth <= element.clientWidth + 1), 'Show code to sign fits its button').toBe(true);
    await expect(waiting.getByRole('link', { name: 'More for A Third Person' })).toBeVisible();
    await expect(page.getByTestId('sampleRowLinkSent')).toContainText('Link sent to s•••@e•••.com at 9:58');
    await expect(page.getByTestId('sampleRowSigningNoPermission').getByRole('button', { name: /Show code to sign/ })).toBeDisabled();

    await expect(page.getByTestId('sampleRowLockedDone').getByRole('button'), 'marks that can no longer be changed have no button').toHaveCount(0);
    await expect(page.getByTestId('sampleRowLockedDone').getByRole('link'), 'and no More').toHaveCount(0);
    await expect(page.getByTestId('sampleRowNoShow').getByRole('button', { name: 'Check in A Sixth Person' }), 'a no-show may still arrive').toBeVisible();
    await expect(page.getByTestId('sampleRowCheckedIn').getByTestId('sampleRowCheckedInTime')).toContainText(/\d{1,2}:\d{2}/);
    await checkNoSidewaysScroll(page);
});

test('More opens the person\'s sheet in the modal, each act a full-width button', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, '/components/roster');

    await page.getByTestId('sampleRowGuestsSome').getByRole('link', { name: 'More for An Eighth Person' }).click();
    const dialog = page.getByTestId('modalDialog');
    await expect(dialog).toContainText('Guests here: 1 of 2');
    const late = dialog.getByRole('button', { name: 'Late' });
    await expect(late).toHaveAttribute('aria-pressed', 'true');
    const lateBox = await late.boundingBox();
    const undoBox = await dialog.getByRole('button', { name: 'Undo check-in' }).boundingBox();
    expect(Math.abs(lateBox.width - undoBox.width), 'each act is as wide as the sheet').toBeLessThan(2);
    expect(lateBox.height).toBeGreaterThanOrEqual(2.75 * REM);
    await checkAccessibility(page);
    await dialog.getByRole('link', { name: 'Close' }).click();
    await expect(dialog).toBeHidden();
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

test('on a desktop a row\'s button stands on the line of its name', async ({ page }) => {
    await page.setViewportSize(DESKTOP);
    await page.goto('/components/roster');
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    const row = page.getByTestId('sampleRowGuests');
    const name = await row.getByTestId('sampleRowGuestsName').boundingBox();
    const checkIn = await row.getByRole('button', { name: 'Check in Another Person' }).boundingBox();
    expect(checkIn.x, 'the button is on the right').toBeGreaterThan(name.x + name.width);
    expect(checkIn.y, 'on the line of the name').toBeLessThan(name.y + name.height);
    expect(checkIn.height).toBeGreaterThanOrEqual(2.75 * REM);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('a row\'s button sends its form and comes back to the page', async ({ page }) => {
        await page.goto('/components/roster');
        await page.getByTestId('sampleRowWaiting').getByRole('button', { name: 'Check in Sample Person' }).click();
        await expect(page).toHaveURL(/\/components\/roster$/);
        await page.getByTestId('sampleRowCompleted').getByRole('button', { name: /Completed, for A Tenth Person/ }).click();
        await expect(page).toHaveURL(/\/components\/roster$/);
        await expect(page.getByTestId('sampleRoster')).toBeVisible();
    });
});
