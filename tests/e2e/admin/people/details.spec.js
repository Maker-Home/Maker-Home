// A person's photo and a value of a field the organization defines, on the Details card of their page
// (docs/design.md ADM-2, MEM-13), at 360 pixels: the card says there is no photo and offers Add a photo,
// whose form opens in the modal and keeps the picture chosen; Edit details takes a value of the sample
// field Pronouns; the card then draws both, each redrawn in place with no load of the page.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** A picture of one pixel, a whole PNG, which the server reads the size of from its header. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

/** The sample field seen wherever a person's name is (server/database/fixtures/Samples/SampleSetWords.php). */
const FIELD = 'Pronouns';

test('an admin adds a person\'s photo and a value of a sample field and sees both on the Details card, at 360 pixels', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Pictured') });
    await page.setViewportSize({ width: NARROWEST, height: 740 });

    await openAdminPage(page, `/admin/people/${person.publicId}`);
    const card = page.getByTestId('details');
    await expect(card.getByTestId('noPersonPhoto')).toContainText('No photo.');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await card.getByRole('link', { name: 'Add a photo' }).click();

    const modal = page.getByTestId('modalDialog');
    await expect(modal.getByTestId('personPhotoForm')).toBeVisible();
    await checkNoSidewaysScroll(page);
    await modal.getByLabel('Photo').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: PIXEL });
    await modal.getByRole('button', { name: 'Save the photo' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The photo was saved.' })).toBeVisible();
    await expect(card.getByTestId('personPicture')).toBeVisible();
    await expect(card.getByRole('link', { name: 'Change the photo' })).toBeVisible();

    await card.getByRole('link', { name: 'Edit' }).click();
    await expect(modal.getByTestId('detailsForm')).toBeVisible();
    await expect(modal).toContainText('Leave a field empty to clear it.');
    await modal.getByLabel(FIELD).fill('they/them');
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The details were saved.' })).toBeVisible();

    await expect(card.getByTestId('ownField').filter({ hasText: 'they/them' })).toBeVisible();
    await expect(card.getByTestId('personPicture')).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
});
