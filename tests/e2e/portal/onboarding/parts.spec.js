// Onboarding's list of steps in the kit (/components/onboarding), on a phone: the page passes axe, fits
// 360 pixels, carries the policy, sets one cookie and logs nothing. At 390 pixels the page does not
// scroll sideways, each step's button stands under its name at the full width of the row, and every
// button is 2.75rem high.

import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { smokeTest } from '../../helpers/smoke.js';
import { NO_STATE } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

test.use({ storageState: NO_STATE });

/** One rem, in CSS pixels. */
const REM = 16;

/** The phone the card is looked at on, in CSS pixels. */
const PHONE = { width: 390, height: 844 };

/** Each sample row that draws a button. */
const WITH_BUTTONS = ['sampleStepIdentity', 'sampleStepPhoto', 'sampleStepCard', 'sampleStepOrientation'];

smokeTest('onboarding\'s steps pass the accessibility check, fit 360 pixels, carry the policy, set one cookie and log nothing', '/components/onboarding');

test('on a phone the page does not scroll sideways and each button is under its name at the full width', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, '/components/onboarding');
    await checkNoSidewaysScroll(page);

    await expect(page.getByTestId('sampleOnboardingCount')).toHaveText('2 of 5 done');
    await expect(page.getByTestId('sampleStepAgreementsAction')).toHaveCount(0);

    for (const testId of WITH_BUTTONS) {
        const row = await page.getByTestId(testId).boundingBox();
        const name = await page.getByTestId(testId).locator('.mh-onboarding__name').boundingBox();
        const button = await page.getByTestId(`${testId}Action`).boundingBox();
        const inside = await page.getByTestId(testId).evaluate((element) => {
            const style = getComputedStyle(element);
            return element.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        });

        expect(button.y, `${testId}: the button stands under the name`).toBeGreaterThan(name.y + name.height);
        expect(Math.abs(button.width - inside), `${testId}: the button is as wide as the row`).toBeLessThan(2);
        expect(button.x + button.width, `${testId}: the button stays inside the row`).toBeLessThanOrEqual(row.x + row.width + 1);
        expect(button.height).toBeGreaterThanOrEqual(2.75 * REM - 0.5);
    }
});
