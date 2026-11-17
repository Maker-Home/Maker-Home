// A certification's card of the kit (/components/certifications), on a phone and on a desktop: the page
// passes axe, fits 360 pixels, carries the policy, sets one cookie and logs nothing. On a phone at 390
// pixels each card's state and its button go under its name, past a level rule, and the button is at
// least 2.25rem high; on a desktop they stand on the right, past an upright rule. Each state is written
// in words. A Details button opens the kit's sample form in the modal.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { smokeTest } from '../../helpers/smoke.js';
import { expect, test } from '../../helpers/watch.js';

/** One rem, in CSS pixels. */
const REM = 16;

/** The phone the card is looked at on, in CSS pixels. */
const PHONE = { width: 390, height: 844 };

/** A desktop, in CSS pixels. */
const DESKTOP = { width: 1280, height: 900 };

/** Each sample card, with the word of its state. */
const STATES = [
    ['sampleCertificationCurrent', 'Current'],
    ['sampleCertificationNoEnd', 'Current'],
    ['sampleCertificationDue', 'Due for renewal'],
    ['sampleCertificationExpired', 'Expired'],
    ['sampleCertificationLapsed', 'Lapsed'],
    ['sampleCertificationRevoked', 'Revoked'],
    ['sampleCertificationNotHeld', 'Not held'],
];

smokeTest('the certification card passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/certifications');

test('on a phone a card\'s state and its button go under its name, and every state is written in words', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, '/components/certifications');

    for (const [testId, word] of STATES) {
        await expect(page.getByTestId(`${testId}State`)).toHaveText(word);
    }

    const card = page.getByTestId('sampleCertificationDue');
    await expect(card).toHaveAccessibleName('Wood lathe');
    await expect(card.getByTestId('sampleCertificationDueDays')).toContainText('Valid until');
    await expect(card.getByTestId('sampleCertificationDueClass')).toContainText('Next class: Wood lathe refresher');
    const name = await page.locator('#sampleCertificationDueName').boundingBox();
    const state = await card.getByTestId('sampleCertificationDueState').boundingBox();
    const details = await card.getByRole('link', { name: 'Details of the next class for Wood lathe' }).boundingBox();

    expect(state.y, 'the state stands under the name').toBeGreaterThan(name.y + name.height);
    expect(Math.abs(state.x - name.x), 'the state starts where the name does').toBeLessThan(2);
    expect(details.x, 'the button is on the right of the state').toBeGreaterThan(state.x + state.width);
    expect(details.height).toBeGreaterThanOrEqual(2.25 * REM);
    await checkNoSidewaysScroll(page);
});

test('on a desktop a card\'s state and its button stand on the right of its name', async ({ page }) => {
    await page.setViewportSize(DESKTOP);
    await page.goto('/components/certifications');
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    const card = page.getByTestId('sampleCertificationLapsed');
    const name = await page.locator('#sampleCertificationLapsedName').boundingBox();
    const state = await card.getByTestId('sampleCertificationLapsedState').boundingBox();
    const details = await card.getByRole('link', { name: 'Details of the next class for Metal lathe' }).boundingBox();
    expect(state.x, 'the state is on the right').toBeGreaterThan(name.x + name.width);
    expect(details.y, 'the button is under the state').toBeGreaterThan(state.y);
    expect(Math.abs(details.x + details.width - (state.x + state.width)), 'the state and the button end at one edge').toBeLessThan(2);
});

test('a Details button opens the kit\'s sample form in the modal', async ({ page }) => {
    await page.setViewportSize(DESKTOP);
    await openPage(page, '/components/certifications');

    await page.getByTestId('sampleCertificationNotHeld').getByRole('link', { name: 'Details of the next class for Vinyl cutter' }).click();
    await expect(page.locator('dialog.mh-modal')).toBeVisible();
    await expect(page).toHaveURL(/\/components\/certifications$/);
});
