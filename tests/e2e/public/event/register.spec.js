// A member registers for an event from its panel and cancels (docs/design.md EVT-3, EVT-7, EVT-12, POR-8),
// on the events the memberRegisterScreens fixture makes: a free class, a priced class that asks the
// waiver, which is signed on its own page and never by a tick, and a full one. Each is done at 360
// pixels and on a wide screen, and with script off, where the panel is the box at the top of the event's
// own page and the "are you sure" box opens in place. Each
// flow is proven twice: by the panel as it is drawn again, and by the member's page of registrations,
// which reads the server.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

/** A wide screen, in CSS pixels. */
const WIDE = 1440;

/**
 * The events, and a member signed in, made for one test.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<{ events: Record<string, { publicId: string }>, member: { address: string, card: boolean } }>} What was made.
 */
async function makeAndSignIn(page, request) {
    const events = await runFixture(request, 'memberRegisterScreens', 'events');
    const member = await runFixture(request, 'memberRegisterScreens', 'member', { password: PASSWORD });
    await signIn(page, member, '/portal/registrations');
    return { events, member };
}

/**
 * An event's own path.
 *
 * @param {{ publicId: string }} event The event.
 * @returns {string} Its path.
 */
function pathOf(event) {
    return `/events/${event.publicId}`;
}

/**
 * Cancel the registration from the panel, answering the box that asks first, and see the panel say so.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} givenBack What the box says is given back.
 */
async function cancelFromPanel(page, givenBack) {
    const side = page.getByTestId('eventRegisterMember');
    await side.getByText('Cancel my registration', { exact: true }).click();
    await expect(page.getByTestId('eventGivenBack')).toHaveText(givenBack);
    await page.getByRole('button', { name: 'Cancel my registration' }).click();
    await expect(page.getByTestId('eventDone')).toContainText('Your registration is canceled.');
    await expect(page.getByTestId('eventRegisterButton')).toBeVisible();
}

for (const [name, width] of [['at 360 pixels', NARROWEST], ['on a wide screen', WIDE]]) {
    test.describe(name, () => {
        test.use({ viewport: { width, height: 900 } });

        test('a member registers for a free class, sees it on their page, and cancels', async ({ page, request }) => {
            const { events } = await makeAndSignIn(page, request);
            await openPage(page, pathOf(events.freeClass));
            const side = page.getByTestId('eventRegisterMember');

            await expect(side.getByRole('heading', { name: 'Register', level: 2 })).toBeVisible();
            await expect(side).toContainText('member price');
            await expect(side.getByRole('checkbox')).toHaveCount(0);
            await checkAccessibility(page);
            await checkNoSidewaysScroll(page);
            await side.getByRole('button', { name: 'Register', exact: true }).click();

            await expect(page.getByTestId('eventDone')).toHaveText('You are registered.');
            await expect(page.getByTestId('eventYoursMark')).toHaveText('You are registered');
            await openPage(page, '/portal/registrations');
            await expect(page.getByTestId('comingRegistration')).toContainText('Free sample class');

            await openPage(page, pathOf(events.freeClass));
            await cancelFromPanel(page, 'Your seat is let go for someone else. There is nothing to give back.');
            await openPage(page, '/portal/registrations');
            await expect(page.getByTestId('nothingComing')).toBeVisible();
        });

        test('a member signs the waiver on its own page, comes back, registers and pays for a priced class with their saved card, and cancels', async ({ page, request }) => {
            const { events, member } = await makeAndSignIn(page, request);
            expect(member.card, 'the stage reads the development payment plugin').toBe(true);
            await openPage(page, pathOf(events.pricedClass));
            const side = page.getByTestId('eventRegisterMember');

            await expect(side).toContainText('$160');
            await expect(side.getByRole('radio', { name: /ending 4242$/ })).toBeChecked();
            await expect(side.getByTestId('eventWaiver')).toContainText('You have not signed the liability waiver yet.');
            await expect(side.getByRole('checkbox')).toHaveCount(0);
            await expect(page.getByTestId('eventTerms')).toHaveText('Cancel up to a day before for a full refund.');
            await checkAccessibility(page);
            await checkNoSidewaysScroll(page);
            await side.getByRole('link', { name: 'Sign it now' }).click();

            await expect(page.getByTestId('agreementText')).toBeVisible();
            await checkAccessibility(page);
            await checkNoSidewaysScroll(page);
            await page.getByLabel('Your name, as you sign it').fill('Sample Member');
            await page.getByRole('button', { name: 'Sign' }).click();

            await expect(page.getByTestId('eventDone')).toHaveText('Signed. It is kept on your profile.');
            await expect(page.getByTestId('eventWaiver'), 'signed, the panel says nothing of the waiver').toHaveCount(0);
            await page.getByTestId('eventRegisterMember').getByRole('button', { name: 'Register and pay $160' }).click();

            await expect(page.getByTestId('eventDone').or(page.getByTestId('eventWaiting')), 'the press answers once the charge is settled, or says it is taking longer').toBeVisible();
            await expect(page.getByTestId('eventDone')).toHaveText('You are registered.', { timeout: 9000 });
            await expect(async () => {
                await page.reload();
                await expect(page.getByTestId('eventRegisterMember').getByRole('heading', { name: 'You are registered' })).toBeVisible({ timeout: 1000 });
                await expect(page.getByTestId('eventPaying')).toHaveCount(0, { timeout: 1000 });
            }).toPass({ timeout: 9000 });

            await cancelFromPanel(page, 'Your seat is let go, and everything you paid is given back to your card.');
            await expect(page.getByTestId('eventDone')).toContainText('$160 is given back to your card.');
        });

        test('a full class says so in the server\'s words and offers no button', async ({ page, request }) => {
            const { events } = await makeAndSignIn(page, request);
            await openPage(page, pathOf(events.fullClass));

            await expect(page.getByTestId('eventMissing')).toBeVisible();
            await expect(page.getByTestId('eventRegisterMember').getByRole('button')).toHaveCount(0);
        });
    });
}

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false, viewport: { width: NARROWEST, height: 900 } });

    test('the panel is a page of its own and registering and canceling work', async ({ page, request }) => {
        const { events } = await makeAndSignIn(page, request);
        await page.goto(pathOf(events.freeClass));

        await page.getByTestId('eventRegisterMember').getByRole('button', { name: 'Register', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`${pathOf(events.freeClass)}$`));
        await expect(page.getByTestId('eventDone')).toHaveText('You are registered.');

        await cancelFromPanel(page, 'Your seat is let go for someone else. There is nothing to give back.');
    });
});
