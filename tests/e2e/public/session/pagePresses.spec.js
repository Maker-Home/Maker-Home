// Everything that follows a press on a session's own page is drawn on that page (docs/design.md EVT-3, EVT-7,
// AGR-5), on the sessions the memberRegisterScreens fixture makes. Opened from a line of the calendar, the
// session is a page of its own: registering, the wait for the charge, "You are registered", the agreement
// signed on its own page in the modal over the session's page, and canceling are each drawn on it. The "are
// you sure" box opens as the modal over the page, and Keep my registration closes it alone. Each is done at 360 pixels and on a wide screen.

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
 * The sessions, and a member signed in, made for one test.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<Record<string, { publicId: string }>>} The sessions made.
 */
async function makeAndSignIn(page, request) {
    const events = await runFixture(request, 'memberRegisterScreens', 'events');
    const member = await runFixture(request, 'memberRegisterScreens', 'member', { password: PASSWORD });
    await signIn(page, member, '/portal/registrations');
    return events;
}

/**
 * Open the calendar and open a session from its line, as a page of its own.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ publicId: string }} session The session.
 * @returns {Promise<import('@playwright/test').Locator>} The session's page.
 */
async function openSession(page, session) {
    await openPage(page, '/');
    await page.locator(`a[data-mh-page][href*="/sessions/${session.publicId}/"]`).first().click();
    await expect(page).toHaveURL(new RegExp(`/sessions/${session.publicId}/[a-z0-9-]+$`));
    const panel = page.getByTestId('eventPanel');
    await expect(panel.getByTestId('eventRegisterMember')).toBeVisible();
    return panel;
}

for (const [name, width] of [['at 360 pixels', NARROWEST], ['on a wide screen', WIDE]]) {
    test.describe(name, () => {
        test.use({ viewport: { width, height: 900 } });

        test('registering for a free class and canceling are drawn on the session\'s page, and Keep closes the box alone', async ({ page, request }) => {
            const events = await makeAndSignIn(page, request);
            const panel = await openSession(page, events.freeClass);

            await panel.getByTestId('eventRegisterMember').getByRole('button', { name: 'Register', exact: true }).click();

            await expect(panel.getByTestId('eventYoursMark')).toBeVisible();
            await expect(panel.getByText('You are registered', { exact: true }), 'the panel says it once').toHaveCount(1);
            await checkAccessibility(page);

            const box = page.getByTestId('modalDialog');
            await panel.locator('summary', { hasText: 'Cancel my registration' }).click();
            await expect(box.getByTestId('eventGivenBack')).toBeVisible();
            await box.getByRole('link', { name: 'Keep my registration' }).click();
            await expect(box, 'Keep closes the box').toBeHidden();
            await expect(panel.getByTestId('eventCancel'), 'and the panel stays').toBeVisible();

            await panel.locator('summary', { hasText: 'Cancel my registration' }).click();
            await box.getByRole('button', { name: 'Cancel my registration' }).click();
            await expect(page.getByText('Registration canceled')).toBeVisible();
            await expect(panel.getByTestId('eventRegisterButton')).toBeVisible();
        });

        test('the agreement signed on its own page in the modal over the session redraws the panel, and paying waits on the page', async ({ page, request }) => {
            const events = await makeAndSignIn(page, request);
            const panel = await openSession(page, events.pricedClass);

            await panel.getByRole('link', { name: 'Sign it now' }).click();
            const dialog = page.getByTestId('modalDialog');
            await expect(dialog.getByTestId('agreementText')).toBeVisible();
            await checkAccessibility(page);
            await dialog.getByLabel('Full name', { exact: true }).fill('Sample Member');
            await dialog.getByLabel('I have read this and I agree.').check();
            await dialog.getByRole('button', { name: 'Sign' }).click();

            await expect(dialog).toBeHidden();
            await expect(page.getByText('Agreement signed')).toBeVisible();
            await expect(panel.getByTestId('eventToSignOne')).toHaveCount(0);
            await panel.getByRole('button', { name: 'Register and pay $160.00' }).click();

            const registered = panel.getByTestId('eventYoursMark');
            await expect(registered.or(panel.getByTestId('eventWaiting')), 'the page says so once the charge is settled, or says it is taking longer').toBeVisible();
            await expect(registered).toBeVisible({ timeout: 9000 });
        });
    });
}
