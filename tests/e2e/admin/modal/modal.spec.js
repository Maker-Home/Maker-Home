// The modal (public/assets/modal.js, <x-modal-page>), on a desktop: Back, Cancel and Escape close it while
// nothing is typed. On a phone it is phone/modal.spec.js.

import { openPage } from '../../helpers/pages.js';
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
