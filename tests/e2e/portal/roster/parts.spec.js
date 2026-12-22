// The roster's parts of the kit (/components/roster), on a phone with touch and on a desktop: the page
// passes axe, fits 360 pixels, carries the policy, sets one cookie and logs nothing. On a phone the scan
// panel's button is as wide as the panel, its view hidden while the panel is closed and shown while it is
// open, and each answer drawn under it. More opens the person's sheet in the modal, each act a full-width
// button. On a desktop a row's button stands on the line of its name.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { smokeTest } from '../../helpers/smoke.js';
import { NO_STATE } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

test.use({ storageState: NO_STATE });

/** One rem, in CSS pixels. */
const REM = 16;

/** The phone the roster is looked at on, in CSS pixels. */
const PHONE = { width: 390, height: 844 };

/** A desktop, in CSS pixels. */
const DESKTOP = { width: 1280, height: 900 };

smokeTest('the roster\'s parts pass the accessibility check, fit 360 pixels, carry the policy, set one cookie and log nothing', '/components/roster');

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
