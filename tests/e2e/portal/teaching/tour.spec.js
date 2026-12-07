// The guided tour of the instructor's card (docs/design.md POR-21, POR-12), at 360 pixels, for a person
// who teaches: an admin named instructor of an open night. The first time they open the night's card, a
// notice offers the tour on the practice class, and nothing is dimmed and no library is loaded there.
// Take the tour opens the practice class set for the tour, where it starts at once and shows all fourteen
// steps in the card's order, each popover at most 300 pixels wide and each lit control scrolled into
// view; Done ends it. The real card then offers it no more and keeps the small "?" link in its
// head, and the practice class does not start it by itself again. Not now ends the offer the same way.
// The watch fails any breach of the content security policy.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The tour's steps' titles, in order. */
const TITLES = [
    'Practice class', 'Who is here', 'Start class', 'Scan a code', 'Add a walk-in', "The walk-in's code", 'Check in',
    'Waiting to sign', 'Show code to sign', 'More', 'Here', 'Mark completed', 'Submit attendance and end class',
    'Ask to move, Ask to cancel',
];

/** The popover is drawn at once, so the checks read it as it stands. */
test.use({ reducedMotion: 'reduce', viewport: { width: NARROWEST, height: 740 } });

/**
 * Sign an admin in and name them instructor of an open night, so Teaching is offered to them.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<string>} The night's card on the member's side.
 */
async function signInTeaching(page, request) {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });
    await openPage(page, `${nightPath}/instructors/new?search=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Instructor added.');
    return `/portal/teaching/${night.event.publicId}`;
}

/**
 * The open step's popover.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {import('@playwright/test').Locator}
 */
const popover = (page) => page.getByRole('dialog');

test('the card offers the tour once, Take the tour runs it through on the practice class, and the link stays', async ({ page, request }) => {
    const card = await signInTeaching(page, request);

    await openPage(page, card);
    await expect(page.getByTestId('tourOffer')).toBeVisible();
    await expect(page.getByTestId('tourOffer')).toContainText('First time here? Take the tour on a practice class.');
    await expect(page.getByTestId('tourAgain')).toBeHidden();
    await expect(popover(page)).toHaveCount(0);
    expect(await page.evaluate(() => typeof window.driver)).toBe('undefined');
    await checkNoSidewaysScroll(page);

    await page.getByTestId('tourOfferTake').click();
    await expect(page).toHaveURL(/\/portal\/teaching\/practice$/);
    const open = popover(page);
    const seen = [];
    for (let step = 1; step <= TITLES.length; step++) {
        await expect(open.locator('.driver-popover-progress-text')).toHaveText(`${step} of ${TITLES.length}`);
        seen.push((await open.locator('.driver-popover-title').textContent()).trim());
        const box = await open.boundingBox();
        expect(box.width, 'The popover is at most 300 pixels wide.').toBeLessThanOrEqual(300);
        const lit = page.locator('.driver-active-element');
        if (step > 1) {
            await expect(lit).toBeInViewport();
        }
        if (step < TITLES.length) {
            await open.getByRole('button', { name: 'Next' }).click();
        }
    }
    expect(seen).toEqual(TITLES);
    await open.getByRole('button', { name: 'Done' }).click();
    await expect(open).toBeHidden();
    await checkNoSidewaysScroll(page);

    await openPage(page, '/portal/teaching/practice');
    await expect(popover(page)).toHaveCount(0);
    await expect(page.getByTestId('tourStart')).toBeVisible();

    await openPage(page, card);
    await expect(page.getByTestId('tourOffer')).toBeHidden();
    await expect(page.getByTestId('tourAgain')).toBeVisible();
    await page.getByTestId('tourAgain').click();
    await expect(page).toHaveURL(/\/portal\/teaching\/practice$/);
    await expect(popover(page)).toContainText('This is a practice class.');
});

test('Not now ends the offer for good and shows the link in its place', async ({ page, request }) => {
    const card = await signInTeaching(page, request);

    await openPage(page, card);
    await page.getByTestId('tourOfferDismiss').click();
    await expect(page.getByTestId('tourOffer')).toBeHidden();
    await expect(page.getByTestId('tourAgain')).toBeVisible();

    await page.reload();
    await expect(page.getByTestId('tourOffer')).toBeHidden();
    await expect(page.getByTestId('tourAgain')).toBeVisible();
});
