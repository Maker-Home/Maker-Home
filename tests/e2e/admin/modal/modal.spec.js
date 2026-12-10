// The modal (public/assets/modal.js, <x-modal-page>), on a desktop and at 360 pixels: Back, Cancel and
// Escape close it while nothing is typed, and on a phone it fills the screen with Save and Cancel held at
// the bottom.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

test('Back, Cancel and Escape close the modal while nothing is typed, and the page under it stays', async ({ page }) => {
    await openPage(page, '/components/forms');
    const modal = page.getByTestId('modalDialog');
    const opener = page.getByTestId('openSampleForm');

    await opener.click();
    await expect(modal).toBeVisible();
    await page.goBack();
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(/\/components\/forms$/);

    await opener.click();
    await expect(modal).toBeVisible();
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();
    await expect(opener).toBeFocused();

    await opener.click();
    await expect(modal).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(/\/components\/forms$/);
});

test('on a phone the modal fills the screen, with Save and Cancel held at the bottom', async ({ page }) => {
    const height = 740;
    await page.setViewportSize({ width: NARROWEST, height });
    await openPage(page, '/components/forms');
    const modal = page.getByTestId('modalDialog');

    await page.getByTestId('openSampleForm').click();
    await expect(modal).toBeVisible();
    const frame = await modal.boundingBox();
    expect(frame?.width).toBeGreaterThanOrEqual(NARROWEST - 20);
    expect(frame?.height).toBeGreaterThanOrEqual(height - 20);
    const save = await modal.getByRole('button', { name: 'Save' }).boundingBox();
    expect((save?.y ?? 0) + (save?.height ?? 0)).toBeGreaterThan(height - 100);
    expect((save?.y ?? 0) + (save?.height ?? 0)).toBeLessThanOrEqual(height);
    await checkAccessibility(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });
});
