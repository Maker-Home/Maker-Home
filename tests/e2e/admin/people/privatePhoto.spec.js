// A person's private photo on their page (docs/design.md MEM-13, MEM-18), at 360 pixels: the card says
// there is none and has no press of its own; the person's Edit opens in the modal and its Private photo
// group keeps the picture chosen; the card then draws it, redrawn in place with no load of the page, with
// no press, the page passes the accessibility check and does not scroll sideways.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** A picture of one pixel, a whole PNG, which the server reads the size of from its header. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

test('a private photo is added in the person\'s Edit and drawn on its card, at 360 pixels', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Oriented') });
    await page.setViewportSize({ width: NARROWEST, height: 740 });

    await openAdminPage(page, `/admin/people/${person.publicId}`);
    const card = page.getByTestId('privatePhoto');
    await expect(card.getByTestId('noPrivatePhoto')).toContainText('No private photo');
    await expect(card.getByRole('link')).toHaveCount(0);
    await page.getByTestId('details').getByRole('link', { name: 'Edit' }).click();

    const modal = page.getByTestId('modalDialog');
    await expect(modal.getByTestId('detailsForm')).toBeVisible();
    await checkNoSidewaysScroll(page);
    await modal.getByTestId('privatePhotoGroup').getByLabel('Picture').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: PIXEL });
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await modal.getByRole('button', { name: 'Save' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'The private photo was saved.' })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await expect(card.getByTestId('privatePhotoPicture')).toBeVisible();
    await expect(card.getByRole('link')).toHaveCount(0);
    await expect(card.getByRole('button')).toHaveCount(0);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
});
