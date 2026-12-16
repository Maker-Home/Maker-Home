// A member registers for a session from its panel and cancels (docs/design.md EVT-3, EVT-7, EVT-12, POR-8),
// on the sessions the memberRegisterScreens fixture makes: a free class, a priced class that asks an
// agreement, which is signed on its own page and never by a tick, and a full one, whose waiting list a member
// joins and leaves at 360 pixels (EVT-31). The rest is done at 360 pixels and on a wide screen, and with script off, where the panel is the box at the top of the session's
// own page and the "are you sure" box opens in place. Each
// flow is proven twice: by the panel as it is drawn again, and by the member's page of registrations,
// which reads the server.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 60_000 });

/** A wide screen, in CSS pixels. */
const WIDE = 1440;

/**
 * The sessions, and a member signed in, made for one test.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<{ sessions: Record<string, { publicId: string }>, member: { address: string, card: boolean } }>} What was made.
 */
async function makeAndSignIn(page, request) {
    const events = await runFixture(request, 'memberRegisterScreens', 'events');
    const member = await runFixture(request, 'memberRegisterScreens', 'member', { password: PASSWORD });
    await signIn(page, member, '/portal/registrations');
    return { events, member };
}

/**
 * A session's own path.
 *
 * @param {{ publicId: string }} session The session.
 * @returns {string} Its path.
 */
function pathOf(session) {
    return `/sessions/${session.publicId}`;
}

/**
 * Cancel the registration from the panel, answering the box that asks first, and see the panel say so.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} givenBack What the box says is refunded.
 */
async function cancelFromPanel(page, givenBack) {
    const side = page.getByTestId('eventRegisterMember');
    await side.locator('summary', { hasText: 'Cancel my registration' }).click();
    await expect(page.getByTestId('eventGivenBack')).toHaveText(givenBack);
    await page.getByRole('button', { name: 'Cancel my registration' }).click();
    // With script the notice is said in the shell's place for notices; with script off it is the page's done line.
    await expect(page.getByTestId('notices').getByTestId('notice').or(page.getByTestId('done'))).toContainText('Registration canceled');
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

            await expect(page.getByTestId('eventYoursMark')).toBeVisible();
            await expect(page.getByTestId('eventPanel').getByText('You are registered', { exact: true }), 'the panel says it once').toHaveCount(1);
            await openPage(page, '/portal/registrations');
            await expect(page.getByTestId('comingRegistration')).toContainText('Make and take class');

            await openPage(page, pathOf(events.freeClass));
            await cancelFromPanel(page, 'Your seat is released for someone else. There is nothing to refund.');
            await openPage(page, '/portal/registrations');
            await expect(page.getByTestId('nothingComing')).toBeVisible();
        });

        test('a member signs an agreement on its own page, comes back, registers and pays for a priced class with their saved card, and cancels', async ({ page, request }) => {
            const { events, member } = await makeAndSignIn(page, request);
            expect(member.card, 'the stage reads the development payment plugin').toBe(true);
            await openPage(page, pathOf(events.pricedClass));
            const side = page.getByTestId('eventRegisterMember');

            await expect(side).toContainText('$160.00');
            await expect(side.getByRole('radio', { name: /ending 4242$/ })).toBeChecked();
            await expect(side.getByTestId('eventToSignOne')).toContainText('You have not signed Liability release yet.');
            await expect(side.getByRole('checkbox')).toHaveCount(0);
            await expect(page.getByTestId('eventTerms')).toHaveText('Cancel up to a day before for a full refund.');
            await checkAccessibility(page);
            await checkNoSidewaysScroll(page);
            await side.getByRole('link', { name: 'Sign it now' }).click();

            await expect(page.getByTestId('agreementText')).toBeVisible();
            await checkAccessibility(page);
            await checkNoSidewaysScroll(page);
            await page.getByLabel('Full name', { exact: true }).fill('Sample Member');
            await page.getByLabel('I have read this and I agree.').check();
            await page.getByRole('button', { name: 'Sign' }).click();

            await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Agreement signed');
            await expect(page.getByTestId('eventToSignOne'), 'signed, the panel asks nothing more').toHaveCount(0);
            await page.getByTestId('eventRegisterMember').getByRole('button', { name: 'Register and pay $160.00' }).click();

            const registered = page.getByTestId('eventYoursMark');
            await expect(registered.or(page.getByTestId('eventWaiting')), 'the press answers once the charge is settled, or says it is taking longer').toBeVisible();
            const waited = await page.getByTestId('eventWaiting').isVisible();
            if (waited) {
                await page.evaluate(() => {
                    window.mhNotLoaded = true;
                });
                await expect(page.locator('#eventYours'), 'the wait is a polite live region').toHaveAttribute('aria-live', 'polite');
            }
            await expect(registered).toBeVisible({ timeout: 9000 });
            if (waited) {
                expect(await page.evaluate(() => window.mhNotLoaded === true), 'the wait read its side in place and drew the result it answered').toBe(true);
            }
            await expect(async () => {
                await page.reload();
                await expect(page.getByTestId('eventYoursMark')).toBeVisible({ timeout: 1000 });
                await expect(page.getByTestId('eventPaying')).toHaveCount(0, { timeout: 1000 });
            }).toPass({ timeout: 9000 });

            await cancelFromPanel(page, 'Your seat is released, and everything you paid is refunded to the payment method you used. What cannot go back that way is added to your credit.');
            await expect(page.getByTestId('refunded')).toContainText('$160.00 is being refunded to the payment method you used.');
        });
    });
}

test.describe('at 360 pixels, a full class', () => {
    test.use({ viewport: { width: NARROWEST, height: 900 } });

    test('a member joins its waiting list, sees their place on the panel and on their page, and leaves', async ({ page, request }) => {
        const { events } = await makeAndSignIn(page, request);
        await openPage(page, pathOf(events.fullClass));
        const side = page.getByTestId('eventRegisterMember');

        await expect(side.getByTestId('eventWaitlistPlace')).toHaveText('This class is full.');
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        await side.getByRole('button', { name: 'Join the waiting list' }).click();

        await expect(side.getByTestId('eventWaitlistPlace')).toHaveText('You are 1st on the waiting list.');
        await expect(page.getByTestId('eventWaitlist')).toBeVisible();
        await checkAccessibility(page);
        await checkNoSidewaysScroll(page);
        await openPage(page, '/portal/registrations');
        await expect(page.getByTestId('waitlistPlace')).toHaveText('You are 1st on the waiting list.');
        await checkNoSidewaysScroll(page);

        await openPage(page, pathOf(events.fullClass));
        await side.locator('summary', { hasText: 'Leave the waiting list' }).click();
        await page.getByRole('button', { name: 'Leave the waiting list' }).click();
        await expect(page.getByTestId('eventRegisterMember').getByRole('button', { name: 'Join the waiting list' })).toBeVisible();
    });
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false, viewport: { width: NARROWEST, height: 900 } });

    test('the panel is a page of its own and registering and canceling work', async ({ page, request }) => {
        const { events } = await makeAndSignIn(page, request);
        await page.goto(pathOf(events.freeClass));

        await page.getByTestId('eventRegisterMember').getByRole('button', { name: 'Register', exact: true }).click();
        await expect(page).toHaveURL(new RegExp(`${pathOf(events.freeClass)}/[a-z0-9-]+$`));
        await expect(page.getByTestId('eventYoursMark')).toBeVisible();

        await cancelFromPanel(page, 'Your seat is released for someone else. There is nothing to refund.');
    });
});
