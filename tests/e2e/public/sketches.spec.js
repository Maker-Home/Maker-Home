// The approved sketches drawn whole from the kit's parts (/components/sketches/visitorHome, visitorPanel,
// memberPanel, memberHome, badge), on a desktop: each passes axe, does not scroll sideways, carries the
// policy, sets one cookie, logs nothing and is drawn in the light theme, which a page for nobody signed in
// is. Then the measures the sketches hold, wide and on a phone: the
// headline block flush under the header with the content 78rem wide, Sign in the small button, List,
// Month and Week on a wide screen alone; the panel's two sides side by side with the line upright, or
// one above the other with the line across and the jump to the member's side; the facts four in a row
// or two by two; the member's panel of one side; and the panel opened in the modal over the component
// page, as wide as what it holds, and closed by its round close. With script off the panel is the box at
// the top of its own page, and its close is a link back to the home. On a phone the member's home has the
// badge button in its header, the standing's warning at the top and the badge tile first under it; on a
// wide screen neither the button nor the tile, and the warning at the top over the calendar. The home has
// no membership card. The badge
// page has no menu, Close, and the code's panel as wide as a phone allows with its lines under it on the
// screen.

import { checkAccessibility } from '../helpers/accessibility.js';
import { NARROWEST, openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

/** The width of the sketches' wide pictures, in CSS pixels. */
const WIDE = 1440;

/** One rem, in CSS pixels. */
const REM = 16;

/** The phone the sketches' narrow pictures are drawn at, in CSS pixels. */
const PHONE = { width: 390, height: 844 };

smokeTest('the visitor\'s home as the sketch draws it passes the accessibility check, does not scroll sideways, carries the policy, sets one cookie and logs nothing in the light theme', '/components/sketches/visitorHome', { theme: 'light' });

smokeTest('the panel for a visitor as the sketch draws it passes the accessibility check, does not scroll sideways, carries the policy, sets one cookie and logs nothing in the light theme', '/components/sketches/visitorPanel', { theme: 'light' });

smokeTest('the panel for a member as the sketch draws it passes the accessibility check, does not scroll sideways, carries the policy, sets one cookie and logs nothing in the light theme', '/components/sketches/memberPanel', { theme: 'light' });

smokeTest('the member\'s home as the sketch draws it passes the accessibility check, does not scroll sideways, carries the policy, sets one cookie and logs nothing in the light theme', '/components/sketches/memberHome', { theme: 'light' });

smokeTest('the badge page as the sketch draws it passes the accessibility check, does not scroll sideways, carries the policy, sets one cookie and logs nothing in the light theme', '/components/sketches/badge', { theme: 'light' });

/**
 * The boxes of the facts of a panel, in order.
 *
 * @param {import('@playwright/test').Locator} facts The facts.
 * @returns {Promise<Array<{ x: number, y: number, width: number, height: number }>>}
 */
async function factBoxes(facts) {
    const boxes = [];
    for (const term of await facts.locator('dt').all()) {
        boxes.push(await term.boundingBox());
    }
    return boxes;
}

test('on a wide screen the headline block stands flush under the header and the content is 78rem wide', async ({ page }) => {
    await page.setViewportSize({ width: WIDE, height: 900 });
    await openPage(page, '/components/sketches/visitorHome');

    const header = await page.getByRole('banner').boundingBox();
    const hero = await page.getByTestId('hero').boundingBox();
    const headline = await page.getByRole('heading', { level: 1 }).boundingBox();
    const signIn = await page.getByTestId('signInLink').boundingBox();

    expect(Math.abs(hero.y - (header.y + header.height)), 'the block is flush under the header').toBeLessThan(2);
    expect(hero.width, 'the block runs the full width').toBeGreaterThanOrEqual(WIDE - 1);
    expect(Math.abs(headline.x - (WIDE - 78 * REM) / 2), 'the content starts 96 pixels in').toBeLessThan(2);
    expect(Math.round(signIn.height), 'Sign in is the small button').toBe(2.25 * REM);
    await expect(page.getByTestId('publicNavigation').getByRole('link', { name: 'Home', exact: true })).toHaveAttribute('aria-current', 'page');

    const calendar = page.getByTestId('sketchCalendar');
    await expect(calendar.getByRole('link', { name: 'Month', exact: true })).toBeVisible();
    await expect(calendar.getByRole('table')).toBeVisible();
    const members = await page.getByTestId('sketchMembersCard').boundingBox();
    expect(Math.round(members.width), 'the side column is 21rem').toBe(21 * REM);
});

test('at 360 pixels the calendar shows its title alone and its chips keep to one row with the rest behind More', async ({ page }) => {
    await page.setViewportSize({ width: NARROWEST, height: 800 });
    await openPage(page, '/components/sketches/visitorHome');

    const calendar = page.getByTestId('sketchCalendar');
    await expect(calendar.getByRole('heading', { name: 'Upcoming' })).toBeVisible();
    await expect(calendar.getByRole('link', { name: 'Month', exact: true })).toBeHidden();
    await expect(calendar.getByRole('table')).toBeHidden();
    const chips = calendar.getByRole('navigation', { name: /^Show in/ });
    const more = chips.getByRole('button', { name: 'More', exact: true });
    const first = await chips.getByRole('link').first().boundingBox();
    const last = await more.boundingBox();
    expect(Math.abs(first.y - last.y), 'the chips shown and More stand in one row').toBeLessThan(2);
    await expect(page.getByTestId('sketchMembersCard')).toBeVisible();
});

test('on a wide screen the panel\'s two sides stand side by side, the line upright, the facts four in a row', async ({ page }) => {
    await page.setViewportSize({ width: WIDE, height: 900 });
    await openPage(page, '/components/sketches/visitorPanel');
    const panel = page.getByTestId('sketchPanel');

    const box = await panel.boundingBox();
    expect(Math.round(box.width), 'the panel of two sides is 58rem wide').toBe(58 * REM);
    const guest = await panel.getByTestId('sketchRegisterNonmember').boundingBox();
    const member = await panel.getByTestId('sketchRegisterMember').boundingBox();
    expect(member.x, 'the member\'s side is to the right').toBeGreaterThanOrEqual(guest.x + guest.width);
    expect(Math.abs(member.y - guest.y), 'the two sides start on one line').toBeLessThan(2);
    const rule = await panel.getByTestId('sketchRegisterRule').boundingBox();
    expect(rule.height, 'the line stands upright').toBeGreaterThan(rule.width);
    await expect(panel.getByTestId('sketchPanelJump')).toBeHidden();

    const facts = await factBoxes(panel.getByTestId('facts'));
    expect(facts).toHaveLength(4);
    expect(Math.abs(facts[3].y - facts[0].y), 'the four facts stand in one row').toBeLessThan(2);
    await expect(panel.getByRole('button', { name: 'Sign in' })).toBeVisible();
    await expect(panel.getByRole('link', { name: 'Close' })).toHaveAttribute('href', '/components/sketches/visitorHome');
});

test('at 360 pixels the panel\'s sides stand one above the other, the line across, and the link jumps to the member\'s side', async ({ page }) => {
    await page.setViewportSize({ width: NARROWEST, height: 800 });
    await openPage(page, '/components/sketches/visitorPanel');
    const panel = page.getByTestId('sketchPanel');

    const guest = await panel.getByTestId('sketchRegisterNonmember').boundingBox();
    const member = await panel.getByTestId('sketchRegisterMember').boundingBox();
    expect(member.y, 'the member\'s side is under the guest\'s').toBeGreaterThanOrEqual(guest.y + guest.height);
    const rule = await panel.getByTestId('sketchRegisterRule').boundingBox();
    expect(rule.width, 'the line lies across').toBeGreaterThan(rule.height);

    const facts = await factBoxes(panel.getByTestId('facts'));
    expect(Math.abs(facts[1].y - facts[0].y), 'two facts stand in a row').toBeLessThan(2);
    expect(facts[2].y, 'the third fact starts the second row').toBeGreaterThan(facts[0].y);

    const jump = panel.getByTestId('sketchPanelJump');
    await expect(jump).toBeVisible();
    await jump.click();
    await expect(page).toHaveURL(/\/components\/sketches\/visitorPanel#sketchRegisterMember$/);
    await expect(panel.getByTestId('sketchRegisterMember').getByLabel('Email address')).toBeInViewport();
});

test('the panel for a member is one side 34rem wide, with two facts in a row and the saved card chosen', async ({ page }) => {
    await page.setViewportSize({ width: WIDE, height: 900 });
    await openPage(page, '/components/sketches/memberPanel');
    const panel = page.getByTestId('sketchMemberPanel');

    const box = await panel.boundingBox();
    expect(Math.round(box.width), 'the panel of one side is 34rem wide').toBe(34 * REM);
    await expect(panel.getByTestId('sketchMemberRegisterNonmember')).toHaveCount(0);
    await expect(panel.getByTestId('sketchMemberRegisterRule')).toHaveCount(0);
    const facts = await factBoxes(panel.getByTestId('facts'));
    expect(facts).toHaveLength(2);
    expect(Math.abs(facts[1].y - facts[0].y), 'the two facts stand in a row').toBeLessThan(2);

    const saved = panel.getByRole('radio', { name: 'Card ending 4242' });
    const another = panel.getByRole('radio', { name: 'Another card' });
    await expect(saved).toBeChecked();
    const first = await saved.boundingBox();
    const second = await another.boundingBox();
    expect(second.y, 'the choices stand one above the other').toBeGreaterThan(first.y + first.height);
    await another.check();
    await expect(another).toBeChecked();
    await expect(page.getByTestId('accountMenu')).toBeVisible();
});

test('the panel opens in the modal over the page, as wide as what it holds, and its round close closes it', async ({ page }) => {
    await page.setViewportSize({ width: WIDE, height: 900 });
    await openPage(page, '/components/start');
    const modal = page.getByTestId('modalDialog');

    await page.getByTestId('openVisitorPanel').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByRole('heading', { name: 'Sample class', level: 1 })).toBeVisible();
    await expect(page).toHaveURL(/\/components\/start$/);
    const two = await modal.boundingBox();
    expect(Math.round(two.width), 'with two sides the dialog is 58rem wide').toBe(58 * REM);
    await checkAccessibility(page);
    await modal.getByRole('link', { name: 'Close' }).click();
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(/\/components\/start$/);

    await page.getByTestId('openMemberPanel').click();
    await expect(modal.getByRole('heading', { name: 'Another sample class', level: 1 })).toBeVisible();
    const one = await modal.boundingBox();
    expect(Math.round(one.width), 'with one side the dialog is 34rem wide').toBe(34 * REM);
    await page.keyboard.press('Escape');
    await expect(modal).toBeHidden();
});

test('at 360 pixels the panel opened in the modal fills the screen', async ({ page }) => {
    await page.setViewportSize({ width: NARROWEST, height: 780 });
    await openPage(page, '/components/start');
    const modal = page.getByTestId('modalDialog');

    await page.getByTestId('openVisitorPanel').click();
    await expect(modal.getByRole('heading', { name: 'Sample class', level: 1 })).toBeVisible();
    const box = await modal.boundingBox();
    expect(Math.round(box.width), 'the dialog fills the screen\'s width').toBe(NARROWEST);
    expect(Math.round(box.height), 'the dialog fills the screen\'s height').toBe(780);
    await checkAccessibility(page);
});

test('on a phone the member\'s home has the badge button, the standing\'s warning at the top and the badge tile first under it', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, '/components/sketches/memberHome');

    const button = page.getByRole('banner').getByRole('link', { name: 'Show my membership QR code' });
    await expect(button).toBeVisible();
    await expect(button).toHaveAttribute('href', '/components/sketches/badge');
    const tile = page.getByTestId('badgeTile');
    await expect(tile).toBeVisible();
    await expect(tile).toContainText('Show my membership QR code');
    await expect(tile).toContainText('Works with no signal.');
    const tileBox = await tile.boundingBox();
    const standing = await page.getByTestId('sketchStanding').boundingBox();
    expect(tileBox.y, 'the tile is first under the standing\'s warning').toBeGreaterThanOrEqual(standing.y + standing.height);
    const toFinish = await page.getByTestId('sketchToFinish').boundingBox();
    const calendar = await page.getByTestId('sketchHomeCalendar').getByRole('heading', { name: 'Upcoming' }).boundingBox();
    const balance = await page.getByTestId('sketchBalance').boundingBox();
    expect(toFinish.y, 'what is left to finish is under the tile').toBeGreaterThanOrEqual(tileBox.y + tileBox.height);
    expect(calendar.y, 'the calendar is under what is left to finish').toBeGreaterThanOrEqual(toFinish.y + toFinish.height);
    expect(balance.y, 'the other cards are under the calendar').toBeGreaterThan(calendar.y);
    expect(Math.round(tileBox.width), 'the tile runs the page\'s width').toBe(PHONE.width - 2 * REM);
});

test('on a wide screen the member\'s home has neither the badge button nor the tile, and the standing\'s warning at the top over the calendar', async ({ page }) => {
    await page.setViewportSize({ width: WIDE, height: 900 });
    await openPage(page, '/components/sketches/memberHome');

    await expect(page.getByTestId('badgeButton')).toBeHidden();
    await expect(page.getByTestId('badgeTile')).toBeHidden();
    const standing = await page.getByTestId('sketchStanding').boundingBox();
    const calendar = await page.getByTestId('sketchHomeCalendar').getByRole('heading', { name: 'Upcoming' }).boundingBox();
    expect(standing.y + standing.height, 'the standing\'s warning stands over the calendar').toBeLessThanOrEqual(calendar.y);
    expect(Math.round(standing.x), 'and starts where the calendar starts').toBe(Math.round(calendar.x));
});

test('on a phone the badge page has no menu, Close, and the code\'s panel as wide as the phone with its lines on the screen', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await openPage(page, '/components/sketches/badge');

    await expect(page.getByRole('link', { name: 'Show the menu' })).toHaveCount(0);
    await expect(page.getByRole('navigation')).toHaveCount(0);
    await expect(page.getByTestId('organizationName')).toHaveText('Sample organization');
    const code = page.getByRole('img', { name: 'Your membership QR code' });
    const box = await code.boundingBox();
    expect(Math.round(box.width), 'the panel is as wide as the page').toBe(PHONE.width - 2 * REM);
    expect(Math.abs(box.width - box.height), 'the panel is square').toBeLessThan(2);
    expect(await code.evaluate((element) => getComputedStyle(element).backgroundColor), 'the panel is white').toBe('rgb(255, 255, 255)');
    await expect(page.getByTestId('badgeTurn')).toHaveText('New code in 5 seconds');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Sample Person');
    await expect(page.getByText('Works with no signal. Hold it up to the reader.')).toBeInViewport({ ratio: 1 });

    await page.getByRole('link', { name: 'Close' }).click();
    await expect(page).toHaveURL(/\/components\/sketches\/memberHome$/);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the panel is the box at the top of its own page, and its close leads back to the home', async ({ page }) => {
        await openPage(page, '/components/sketches/visitorPanel');
        const panel = page.getByTestId('sketchPanel');

        await expect(panel).toBeVisible();
        await expect(page.getByTestId('modalDialog')).toBeHidden();
        await panel.getByRole('link', { name: 'Close' }).click();
        await expect(page).toHaveURL(/\/components\/sketches\/visitorHome$/);
        await expect(page.getByTestId('hero')).toBeVisible();
    });
});
