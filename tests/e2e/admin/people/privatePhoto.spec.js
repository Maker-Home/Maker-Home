// A person's private photo on their page (docs/design.md MEM-13, MEM-18), at 360 pixels: the Private photo
// card of the Details section, which is the page's form, says there is none; the picture chosen in its field
// is saved by the head's Save, and the card then draws it, redrawn in place with no load of the page; the
// page passes the accessibility check and does not scroll sideways.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** A picture of one pixel, a whole PNG, which the server reads the size of from its header. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

test('a private photo is chosen on the person\'s page, saved by Save and drawn on its card, at 360 pixels', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Oriented') });
    await page.setViewportSize({ width: NARROWEST, height: 740 });

    await openAdminPage(page, `/admin/people/${person.publicId}`);
    const card = page.getByTestId('privatePhotoGroup');
    await expect(card.getByTestId('privatePhotoGroupNone')).toContainText('No private photo');
    await checkNoSidewaysScroll(page);
    await card.getByLabel('Picture').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: PIXEL });
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByTestId('notice').filter({ hasText: 'The private photo was saved.' })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await expect(page.getByTestId('privatePhotoGroup').getByTestId('privatePhotoGroupPicture')).toBeVisible();
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
});
