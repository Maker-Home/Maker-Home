// One event's own page, /events/{eventId} (docs/design.md EVT-2, EVT-12, EVT-28, SEC-16, SEC-19), on the
// events the publicEventScreens fixture makes: each state passes the accessibility check and fits 360
// pixels; for a visitor the two sides stand side by side on a wide screen and one above the other at 360
// pixels, each with its price, the nonmember's form on one and the sign-in on the other; a sign-in from the member's side comes back to the event, which then shows the member's side
// alone; an open night and a fair held elsewhere, which nobody registers for, each say so on one line; an
// event for members draws its title, when it is, the server's sentence, and the plans with the way to join beside the
// sign-in; a draft and a private booking are not
// found. Opened from a line of the calendar it is the modal over the calendar, showing its own address,
// and Back closes it. With script off it is the box at the top of its own page.
//
// The line of the calendar that opens it is drawn by the calendar's own package; these specs find it by
// the address it leads to, once the two are joined.

import { PASSWORD } from '../../admin/adminSession.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

/** A wide screen, in CSS pixels. */
const WIDE = 1440;

/** One rem, in CSS pixels. */
const REM = 16;

/**
 * The events of each state, made for this spec.
 *
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<Record<string, { type: string, publicId: string }>>} The events, by state.
 */
async function makeEvents(request) {
    return runFixture(request, 'publicEventScreens', 'events');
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
 * Sign in on the member's side of an event's panel, with the frontend's own form.
 *
 * @param {import('@playwright/test').Locator} panel The panel.
 * @param {string} address The sign-in address.
 */
async function signInOnPanel(panel, address) {
    const side = panel.getByTestId('eventRegisterMember');
    await side.getByLabel('Email address').fill(address);
    await side.getByLabel('Password').fill(PASSWORD);
    await side.getByRole('button', { name: 'Sign in' }).click();
}

test('on a wide screen a visitor sees the two sides side by side, each price, the nonmember\'s form and the closing line', async ({ page, request }) => {
    const events = await makeEvents(request);
    await page.setViewportSize({ width: WIDE, height: 900 });
    await openPage(page, pathOf(events.twoPriceClass));
    const panel = page.getByTestId('eventPanel');

    expect(Math.round((await panel.boundingBox()).width), 'the panel of two sides is 58rem wide').toBe(58 * REM);
    const nonmember = await panel.getByTestId('eventRegisterNonmember').boundingBox();
    const member = await panel.getByTestId('eventRegisterMember').boundingBox();
    expect(member.x, 'the member\'s side is to the right').toBeGreaterThanOrEqual(nonmember.x + nonmember.width);
    const rule = await panel.getByTestId('eventRegisterRule').boundingBox();
    expect(rule.height, 'the line stands upright').toBeGreaterThan(rule.width);
    await expect(panel.getByTestId('eventPanelJump')).toBeHidden();

    await expect(panel.getByRole('heading', { name: /^Make and take class /, level: 1 })).toBeVisible();
    await expect(panel.getByTestId('eventFacts')).toContainText('8 of 8 left');
    await expect(panel.getByTestId('eventFacts')).toContainText('$15.00');
    await expect(panel.getByTestId('eventRegisterNonmember')).toContainText('Not a member? Register here');
    await expect(panel.getByTestId('eventRegisterNonmember')).toContainText('$35.00');
    await expect(panel.getByTestId('eventPurchaseButton')).toHaveText('Continue to payment');
    await expect(panel.getByTestId('eventRegisterMember')).toContainText('Members pay the member price.');
    await expect(panel.getByTestId('eventRegisterMember')).toContainText('$20.00');
    await expect(panel.getByRole('button', { name: 'Sign in' })).toBeVisible();
    await expect(panel.getByTestId('eventPanelFoot')).toContainText('for a full refund');
    await expect(panel.getByRole('checkbox')).toHaveCount(0);
});

test('at 360 pixels the sides stand one above the other and the link jumps to the member\'s side', async ({ page, request }) => {
    const events = await makeEvents(request);
    await page.setViewportSize({ width: NARROWEST, height: 800 });
    await openPage(page, pathOf(events.freeForMembers));
    const panel = page.getByTestId('eventPanel');

    const nonmember = await panel.getByTestId('eventRegisterNonmember').boundingBox();
    const member = await panel.getByTestId('eventRegisterMember').boundingBox();
    expect(member.y, 'the member\'s side is under the nonmember\'s').toBeGreaterThanOrEqual(nonmember.y + nonmember.height);
    await expect(panel.getByTestId('eventRegisterMember')).toContainText('Free');
    await expect(panel.getByTestId('eventRegisterMember')).toContainText('for members');

    await panel.getByTestId('eventPanelJump').click();
    await expect(panel.getByTestId('eventRegisterMember').getByLabel('Email address')).toBeInViewport();
});

test('a member who signs in from the panel comes back to the event and sees their own side alone', async ({ page, request }) => {
    const events = await makeEvents(request);
    const member = await runFixture(request, 'publicEventScreens', 'member', { password: PASSWORD });
    await openPage(page, pathOf(events.twoPriceClass));

    await signInOnPanel(page.getByTestId('eventPanel'), member.address);

    await expect(page).toHaveURL(new RegExp(`${pathOf(events.twoPriceClass)}$`));
    const panel = page.getByTestId('eventPanel');
    await expect(page.getByTestId('portalNavigation')).toHaveCount(1);
    await expect(panel.getByTestId('eventRegisterNonmember')).toHaveCount(0);
    await expect(panel.getByRole('heading', { name: 'Register', level: 2 })).toBeVisible();
    await expect(panel.getByTestId('eventRegisterMember')).toContainText('$20.00');
    await expect(panel.getByTestId('eventRegisterMember')).toContainText('member price');
    await expect(panel.getByTestId('eventMethod')).toContainText('Another card');
    await expect(panel.getByTestId('eventRegisterButton')).toHaveText('Register and pay $35.00');
    await expect(panel.getByLabel('Password')).toHaveCount(0);
    // The panel of one side is 34rem wide where the screen is wider than that, and fits a phone's screen.
    const width = Math.round((await panel.boundingBox()).width);
    const screen = page.viewportSize()?.width ?? 0;
    if (screen > 34 * REM) {
        expect(width, 'the panel of one side is 34rem wide').toBe(34 * REM);
    } else {
        expect(width, 'the panel of one side fits the phone\'s screen').toBeLessThanOrEqual(screen);
    }
    await checkAccessibility(page);
});

test('a refused sign-in comes back to the event with the server\'s words and an empty form', async ({ page, request }) => {
    const events = await makeEvents(request);
    await openPage(page, pathOf(events.twoPriceClass));

    await signInOnPanel(page.getByTestId('eventPanel'), 'nobody.on.file@example.org');

    await expect(page).toHaveURL(new RegExp(`${pathOf(events.twoPriceClass)}$`));
    const side = page.getByTestId('eventRegisterMember');
    await expect(side.getByTestId('signInError')).toBeVisible();
    await expect(side.getByLabel('Password')).toHaveValue('');
    await checkAccessibility(page);
});

test('an open night and a fair held elsewhere each say no sign-up is needed', async ({ page, request }) => {
    const events = await makeEvents(request);

    await openPage(page, pathOf(events.openNight));
    await expect(page.getByTestId('eventWay')).toHaveText('No sign-up needed. Just come.');
    await expect(page.getByTestId('eventRegister')).toHaveCount(0);

    await openPage(page, pathOf(events.elsewhere));
    await expect(page.getByTestId('eventWay')).toHaveText('No sign-up needed. Just come.');
    await expect(page.getByTestId('eventFacts')).toContainText('The parking lot');
});

test('a series says from its first day and names each meeting\'s day, and a canceled class says why', async ({ page, request }) => {
    const events = await makeEvents(request);

    await openPage(page, pathOf(events.series));
    await expect(page.getByTestId('eventFacts')).toContainText('From ');
    await expect(page.getByTestId('eventMeetings')).toContainText('Meets on ');

    await openPage(page, pathOf(events.canceled));
    await expect(page.getByTestId('eventPanelNotice')).toHaveText('Canceled: The instructor is unwell.');
    await expect(page.getByTestId('eventRegister')).toHaveCount(0);
});

test('an event for members draws its title, when it is, the server\'s sentence, the way to join beside the sign-in, and a draft and a private booking are refused with the way to sign in', async ({ page, request }) => {
    const events = await makeEvents(request);

    expect((await page.goto(pathOf(events.forMembers))).status()).toBe(200);
    await expect(page.getByTestId('eventPanel').getByRole('heading', { level: 1 })).toBeVisible();
    await expect(page.getByTestId('eventFacts')).toContainText('When');
    await expect(page.getByTestId('eventFacts')).not.toContainText('Seats');
    await expect(page.getByTestId('eventPanelNotice')).toHaveText('This is for members.');
    await expect(page.getByTestId('eventRegisterMember').getByLabel('Password')).toBeVisible();
    const join = page.getByTestId('eventRegisterNonmember');
    await expect(join.getByRole('heading', { name: 'Not a member yet?', level: 2 })).toBeVisible();
    await expect(join.getByTestId('eventJoinButton')).toHaveAttribute('href', '/join');
    await checkAccessibility(page);

    for (const hidden of [events.draft, events.privateBooking]) {
        expectErrorStatus(page, pathOf(hidden), 403);
        expect((await page.goto(pathOf(hidden))).status()).toBe(403);
        await expect(page.getByTestId('eventPanel')).toHaveCount(0);
        await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', 'permissionMissing');
        await expect(page.getByTestId('signInLink')).toHaveAttribute('href', new RegExp(`returnTo=${encodeURIComponent(pathOf(hidden))}`));
    }
});

test('opened from a line of the calendar it is the modal over the calendar, with its own address, and Back closes it', async ({ page, request }) => {
    const events = await makeEvents(request);
    await page.setViewportSize({ width: WIDE, height: 900 });
    await openPage(page, '/');
    const modal = page.getByTestId('modalDialog');

    await page.locator(`a[data-mh-modal][href$="${pathOf(events.twoPriceClass)}"]`).first().click();

    await expect(modal.getByTestId('eventRegisterNonmember')).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`${pathOf(events.twoPriceClass)}$`));
    expect(Math.round((await modal.boundingBox()).width), 'with two sides the dialog is 58rem wide').toBe(58 * REM);
    await checkAccessibility(page);
    await page.goBack();
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/);

    await page.locator(`a[data-mh-modal][href$="${pathOf(events.openNight)}"]`).first().click();
    await expect(modal.getByTestId('eventWay')).toBeVisible();
    await modal.getByRole('link', { name: 'Close' }).click();
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/);
});

test('at 360 pixels the modal fills the screen', async ({ page, request }) => {
    const events = await makeEvents(request);
    await page.setViewportSize({ width: NARROWEST, height: 780 });
    await openPage(page, '/');
    const modal = page.getByTestId('modalDialog');

    await page.locator(`a[data-mh-modal][href$="${pathOf(events.twoPriceClass)}"]`).first().click();

    await expect(modal.getByTestId('eventRegisterNonmember')).toBeVisible();
    const box = await modal.boundingBox();
    expect(Math.round(box.width), 'the dialog fills the screen\'s width').toBe(NARROWEST);
    expect(Math.round(box.height), 'the dialog fills the screen\'s height').toBe(780);
    await checkAccessibility(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the event is the box at the top of its own page, and its close leads to the calendar', async ({ page, request }) => {
        const events = await makeEvents(request);
        await openPage(page, pathOf(events.twoPriceClass));
        const panel = page.getByTestId('eventPanel');

        await expect(panel).toBeVisible();
        await expect(page.getByTestId('modalDialog')).toBeHidden();
        await panel.getByRole('link', { name: 'Close' }).click();
        await expect(page).toHaveURL(/^https?:\/\/[^/]+\/$/);
    });
});
