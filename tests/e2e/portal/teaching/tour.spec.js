// The guided tour of the instructor's card (docs/design.md POR-21, POR-12), at 360 pixels, for a person
// who teaches: an admin named instructor of a class that takes registrations here, since a session nobody
// registers for has no roster and makes nobody its teacher. The first time they open the class's card, a
// notice offers the tour; Not now ends the offer for good and keeps the small "?" link in the card's head,
// beside Class options. The bar's Scan, which the tour's step of the scan lights, opens the scan page in the
// kit's modal over the card, and its Close brings the card back.
// The watch fails any breach of the content security policy.

import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test.use({ viewport: { width: NARROWEST, height: 740 } });

/**
 * Sign an admin in and name them instructor of a class that takes registrations here, so they teach it
 * and Teaching is offered to them.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<string>} The class's card on the member's side.
 */
async function signInTeaching(page, request) {
    const sessions = await runFixture(request, 'publicSessionScreens', 'events');
    const session = sessions.twoPriceClass;
    const sessionPath = `/admin/sessions/${session.publicId}`;
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: sessionPath });
    await openPage(page, `${sessionPath}/instructors/new?search=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();
    await expect(page.getByTestId('instructors').getByTestId('instructor')).toHaveCount(1);
    return `/portal/teaching/${session.publicId}`;
}

test('Not now ends the offer for good and shows the link in its place', async ({ page, request }) => {
    const card = await signInTeaching(page, request);

    await openPage(page, card);
    await page.getByTestId('tourOfferDismiss').click();
    await expect(page.getByTestId('tourOffer')).toBeHidden();
    await expect(page.getByTestId('tourAgain')).toBeVisible();

    await page.reload();
    await expect(page.getByTestId('tourOffer')).toBeHidden();
    await expect(page.getByTestId('tourAgain')).toBeVisible();
    await expect(page.getByTestId('classOptions')).toBeVisible();
});

test('Scan opens the scan page in the modal over the card, and Close brings the card back', async ({ page, request }) => {
    const card = await signInTeaching(page, request);

    await openPage(page, card);
    await expect(page.getByTestId('scanButton')).toHaveAttribute('data-mh-tour-target', 'scanPanel');
    await page.getByTestId('scanButton').click();
    const dialog = page.locator('dialog[data-mh-modal]');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('heading', { name: 'Scan' })).toBeVisible();
    await dialog.getByTestId('modalClose').click();
    await expect(dialog).toBeHidden();
    await expect(page.getByTestId('cardBar')).toBeVisible();
});
