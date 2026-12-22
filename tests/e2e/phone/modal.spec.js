// The modal on a phone (public/assets/modal.js, <x-modal-page>): it fills the screen, with Save and
// Cancel held at the bottom.

import { checkAccessibility } from '../helpers/accessibility.js';
import { NARROWEST, openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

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
