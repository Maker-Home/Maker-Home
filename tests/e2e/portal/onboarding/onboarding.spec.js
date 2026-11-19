// Onboarding a new member on a phone (docs/design.md MEM-22, MEM-13, MEM-18, POR-12): an admin who may
// record an ID check finds a person by a name typed on the first page, opens them, checks their ID with
// the legal name corrected, and takes their orientation photo, each form in the modal and each save drawn
// in place. A second admin who opens the same person then sees both steps done, with who did each. The
// person's legal name, as corrected, is read back through the API. The page passes the accessibility
// check and does not scroll sideways at 360 pixels.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these pages are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** A picture of one pixel, a whole PNG. */
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', 'base64');

test.use({ viewport: { width: NARROWEST, height: 740 } });

test('a person found by name has their ID checked with the legal name corrected and a photo taken, and a second admin sees both with who did them', async ({ page, request, browser }) => {
    const name = ownWord('Onboarded');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/portal/onboarding' });

    await openPage(page, '/portal/onboarding');
    await page.getByLabel('Type a name').fill(name);
    await page.getByTestId('onboardingSearch').click();
    await expect(page).toHaveURL(/\/portal\/onboarding\?q=/);
    const row = page.getByTestId('onboardingPerson').filter({ has: page.getByTestId('personName').getByText(name, { exact: true }) });
    await expect(row).toHaveCount(1);
    await checkNoSidewaysScroll(page);
    await row.getByTestId('personOpen').click();
    await expect(page).toHaveURL(new RegExp(`/portal/onboarding/${person.publicId}$`));
    await expect(page.getByTestId('stepIdentityLine')).toHaveText('Not checked yet.');

    await page.getByTestId('stepIdentityAction').click();
    const modal = page.getByTestId('modalDialog');
    const check = modal.getByTestId('identityCheckForm');
    await expect(check).toBeVisible();
    await check.getByLabel('Legal name').fill(`${name} Corrected`);
    await check.getByLabel('Document type').selectOption('drivingLicense');
    await check.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notices')).toContainText('ID check recorded.');
    await expect(page.getByTestId('onboardingLegalName')).toHaveText(`Legal name: ${name} Corrected`);
    await expect(page.getByTestId('stepIdentityLine')).toHaveText(/^ID checked at \d{1,2}:\d{2} by .+ · Driving license$/);

    await page.getByTestId('stepPhotoAction').click();
    const photo = modal.getByTestId('orientationPhotoForm');
    await expect(photo).toBeVisible();
    await photo.getByLabel('Orientation photo').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: PIXEL });
    await photo.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notices')).toContainText('Photo saved.');
    await expect(page.getByTestId('onboardingPicture')).toBeVisible();
    await expect(page.getByTestId('stepPhotoLine')).toHaveText(/^Photo taken at \d{1,2}:\d{2} by .+$/);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);

    const read = await page.request.get(`/portal/onboarding/${person.publicId}/identityChecks/new`);
    expect(await read.text()).toContain(`value="${name} Corrected"`);

    const second = await browser.newContext({ viewport: { width: NARROWEST, height: 740 } });
    const other = await second.newPage();
    await signInAsAdmin(other, request, { ...AS_ADMIN, path: `/portal/onboarding/${person.publicId}` });
    await openPage(other, `/portal/onboarding/${person.publicId}`);
    await expect(other.getByTestId('stepIdentityLine')).toHaveText(/^ID checked at \d{1,2}:\d{2} by .+ · Driving license$/);
    await expect(other.getByTestId('stepPhotoLine')).toHaveText(/^Photo taken at \d{1,2}:\d{2} by .+$/);
    await expect(other.getByTestId('stepIdentityMark')).toContainText('Done');
    await expect(other.getByTestId('stepPhotoMark')).toContainText('Done');
    await second.close();
});
