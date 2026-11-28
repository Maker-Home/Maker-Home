// A person's photo and a value of a field the organization defines, in the Details section of their page
// (docs/design.md ADM-2, MEM-13), which is its form, at 360 pixels: the Photo card says there is no photo;
// the picture chosen in its field and a value of the sample field Pronouns go in one Save of the head; the
// section then draws both, redrawn in place with no load of the page.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** A picture of one pixel, a whole PNG, which the server reads the size of from its header. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

/** The sample field seen wherever a person's name is (server/database/fixtures/Samples/SampleSetWords.php). */
const FIELD = 'Pronouns';

test('an admin adds a person\'s photo and a value of a sample field in the Details section and sees both, at 360 pixels', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Pictured') });
    await page.setViewportSize({ width: NARROWEST, height: 740 });

    await openAdminPage(page, `/admin/people/${person.publicId}`);
    const form = page.getByTestId('personForm');
    await expect(form.getByTestId('photoGroupNone')).toContainText('No photo.');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await checkNoSidewaysScroll(page);
    await expect(form).toContainText('Leave a field empty to clear it.');
    await form.getByLabel(FIELD).fill('they/them');
    await form.getByTestId('photoGroup').getByLabel('Picture').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: PIXEL });
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The details were saved.' })).toBeVisible();

    await expect(page.getByTestId('personForm').getByLabel(FIELD)).toHaveValue('they/them');
    await expect(page.getByTestId('personForm').getByTestId('photoGroupPicture')).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
});
