// A person's orientation photo on their page (docs/design.md MEM-13, MEM-18), at 360 pixels: the card says
// there is none and offers Add a photo, whose form opens in the modal and keeps the picture chosen; the card
// then draws it with Replace and no Remove, redrawn in place with no load of the page, the page passes the accessibility check and does not scroll
// sideways.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** A picture of one pixel, a whole PNG, which the server reads the size of from its header. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

test('an orientation photo is added from the card in the modal and drawn with replace, at 360 pixels', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Oriented') });
    await page.setViewportSize({ width: NARROWEST, height: 740 });

    await openAdminPage(page, `/admin/people/${person.publicId}`);
    const card = page.getByTestId('orientationPhoto');
    await expect(card.getByTestId('noOrientationPhoto')).toContainText('No orientation photo');
    await card.getByRole('link', { name: 'Add a photo' }).click();

    const modal = page.getByTestId('modalDialog');
    await expect(modal.getByTestId('orientationPhotoForm')).toBeVisible();
    await checkNoSidewaysScroll(page);
    await modal.getByLabel('Photo').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: PIXEL });
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await modal.getByRole('button', { name: 'Save' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'The orientation photo was saved.' })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await expect(card.getByTestId('orientationPicture')).toBeVisible();
    await expect(card.getByRole('link', { name: 'Replace' })).toBeVisible();
    await expect(card.getByText('Remove')).toHaveCount(0);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
});
