// The onboarding tool's photo step on a phone (docs/design.md MEM-22, MEM-13) with a photo as a phone's
// camera makes it, 4000 by 3000 pixels and 6 MB: the picture field makes it smaller in the browser before
// it is sent (referenceFrontend/public/assets/camera.js), the form sends the smaller
// one in place, and the photo is saved.

import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, openPage } from '../../helpers/pages.js';
import { heldIn, makePicture } from '../../helpers/pictures.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these pages are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test.use({ viewport: { width: NARROWEST, height: 740 } });

test('a phone\'s photo is made smaller before it is sent, and is saved', async ({ page, request }) => {
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Photographed') });
    await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/portal/onboarding' });
    await openPage(page, `/portal/onboarding/${person.publicId}`);

    await page.getByTestId('stepPhotoAction').click();
    const form = page.getByTestId('modalDialog').getByTestId('orientationPhotoForm');
    await expect(form).toBeVisible();
    const field = form.getByLabel('Orientation photo');
    const photo = await makePicture(page, { name: 'camera.jpg', type: 'image/jpeg', width: 4000, height: 3000, bytes: 6_000_000 });

    await field.setInputFiles(photo);
    await expect.poll(async () => (await heldIn(field))?.type).toBe('image/jpeg');
    const [sending] = await Promise.all([
        page.waitForRequest((one) => one.method() === 'POST' && one.url().endsWith(`/portal/onboarding/${person.publicId}/orientationPhoto`)),
        form.getByRole('button', { name: 'Save' }).click(),
    ]);

    expect(sending.postDataBuffer().length, 'what is sent is a fraction of the photo').toBeLessThan(1_000_000);
    await expect(page.getByTestId('notices')).toContainText('Photo saved.');
    await expect(page.getByTestId('onboardingPicture')).toBeVisible();
});
