// Everything that follows a press on an event's panel stays in the panel (docs/design.md EVT-3, EVT-7,
// AGR-5), on the events the memberRegisterScreens fixture makes. Opened from a line of the calendar, the
// panel is the modal over the calendar: registering, the wait for the charge, "You are registered", the
// agreement signed on its own page and coming back, and canceling are each drawn in the same modal, the
// page under it is never loaded again and no sentence is put at the top of it. Keep my registration
// closes the "are you sure" box alone. Once the panel closes after a press in it, the calendar under it
// draws its marks again in place (public/assets/parts.js): the line of the class registered for says so,
// with the page still not loaded again. Each is done at 360 pixels and on a wide screen.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

/** A wide screen, in CSS pixels. */
const WIDE = 1440;

/**
 * The events, and a member signed in, made for one test.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<Record<string, { publicId: string }>>} The events made.
 */
async function makeAndSignIn(page, request) {
    const events = await runFixture(request, 'memberRegisterScreens', 'events');
    const member = await runFixture(request, 'memberRegisterScreens', 'member', { password: PASSWORD });
    await signIn(page, member, '/portal/registrations');
    return events;
}

/**
 * Open the calendar, mark the page so that loading it again would be seen, and open an event's panel
 * from its line, as the modal.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ publicId: string }} event The event.
 * @returns {Promise<import('@playwright/test').Locator>} The modal.
 */
async function openPanel(page, event) {
    await openPage(page, '/');
    await page.evaluate(() => {
        window.mhNotLoadedAgain = true;
    });
    await page.locator(`a[data-mh-modal][href$="/events/${event.publicId}"]`).first().click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal.getByTestId('eventRegisterMember')).toBeVisible();
    return modal;
}

/**
 * Assert that the page under the modal was not loaded again and holds no sentence at its top.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectPageUnderKept(page) {
    expect(await page.evaluate(() => window.mhNotLoadedAgain === true), 'the page under the modal is not loaded again').toBe(true);
    await expect(page.locator('main [data-testid="done"]')).toHaveCount(0);
}

for (const [name, width] of [['at 360 pixels', NARROWEST], ['on a wide screen', WIDE]]) {
    test.describe(name, () => {
        test.use({ viewport: { width, height: 900 } });

        test('registering for a free class and canceling stay in the modal, and Keep closes the box alone', async ({ page, request }) => {
            const events = await makeAndSignIn(page, request);
            const modal = await openPanel(page, events.freeClass);

            await modal.getByTestId('eventRegisterMember').getByRole('button', { name: 'Register', exact: true }).click();

            await expect(modal.getByTestId('eventYoursMark')).toBeVisible();
            await expect(modal.getByText('You are registered', { exact: true }), 'the panel says it once').toHaveCount(1);
            await expect(modal).toBeVisible();
            await expectPageUnderKept(page);
            await checkAccessibility(page);

            await modal.locator('summary', { hasText: 'Cancel my registration' }).click();
            await modal.getByRole('link', { name: 'Keep my registration' }).click();
            await expect(modal, 'Keep closes the box, and the panel stays').toBeVisible();
            await expect(modal.getByTestId('eventGivenBack')).toBeHidden();

            await modal.locator('summary', { hasText: 'Cancel my registration' }).click();
            await modal.getByRole('button', { name: 'Cancel my registration' }).click();
            await expect(modal.getByTestId('done')).toContainText('Registration canceled');
            await expect(modal.getByTestId('eventRegisterButton')).toBeVisible();
            await expectPageUnderKept(page);
        });

        test('closing the panel after registering redraws the calendar\'s marks in place', async ({ page, request }) => {
            const events = await makeAndSignIn(page, request);
            const modal = await openPanel(page, events.freeClass);
            const line = page.locator(`a.mh-event[href$="/events/${events.freeClass.publicId}"]`).first();
            await expect(line).not.toContainText('You are registered');

            await modal.getByTestId('eventRegisterMember').getByRole('button', { name: 'Register', exact: true }).click();
            await expect(modal.getByTestId('eventYoursMark')).toBeVisible();
            await modal.getByTestId('eventPanelClose').click();

            await expect(modal).toBeHidden();
            await expect(line).toContainText('You are registered');
            await expectPageUnderKept(page);
        });

        test('the agreement signed on its own page in the modal comes back to the panel, and paying waits in it', async ({ page, request }) => {
            const events = await makeAndSignIn(page, request);
            const modal = await openPanel(page, events.pricedClass);

            await modal.getByRole('link', { name: 'Sign it now' }).click();
            await expect(modal.getByTestId('agreementText')).toBeVisible();
            await expectPageUnderKept(page);
            await checkAccessibility(page);
            await modal.getByLabel('Full name', { exact: true }).fill('Sample Member');
            await modal.getByLabel('I have read this and I agree.').check();
            await modal.getByRole('button', { name: 'Sign' }).click();

            await expect(modal.getByTestId('done')).toHaveText('Agreement signed');
            await expect(modal.getByTestId('eventToSignOne')).toHaveCount(0);
            await modal.getByRole('button', { name: 'Register and pay $160.00' }).click();

            const registered = modal.getByTestId('eventYoursMark');
            await expect(registered.or(modal.getByTestId('eventWaiting')), 'the press answers in the modal once the charge is settled, or says it is taking longer').toBeVisible();
            await expect(registered).toBeVisible({ timeout: 9000 });
            await expectPageUnderKept(page);
        });
    });
}
