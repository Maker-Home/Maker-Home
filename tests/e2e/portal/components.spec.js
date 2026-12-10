// The portal face's smoke, on a phone with touch: the component pages' overview and each group's page in
// the portal's layout, and the overview in the kit's own shell for the member area (docs/design.md D168). Then what the kit's parts do on a phone: the
// menu is a sheet opened by a link to its id, with the switch first, with script on and off; a dropdown
// opens as a sheet from the foot of the screen, with Cancel, and closes by Cancel, the backdrop, Escape and
// a turn past the breakpoint, and with script off by its button; a table stacks its rows as blocks and
// leaves out a minor cell; the calendar is a list by day with no month; the gallery wraps within the screen and
// a thumbnail opens in the modal.

import { openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

smokeTest('the component page in the portal layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/portal');

for (const group of ['start', 'pages', 'lists', 'forms', 'cards', 'telling', 'navigation', 'flows', 'calendar']) {
    smokeTest(`the kit's page of the group ${group} in the portal layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing`, `/components/${group}/portal`);
}

smokeTest('the component page in the kit\'s member shell passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/shell/member');

/**
 * Open the menu's sheet, see the switch first in it and the entries under it, and close it again.
 *
 * @param {import('@playwright/test').Page} page The page, on a phone.
 */
async function openAndCloseTheSheet(page) {
    const menu = page.getByTestId('portalNavigation');
    await expect(menu).toBeHidden();
    await expect(page.getByTestId('areaSwitch')).toBeHidden();

    await page.getByRole('link', { name: 'Show the menu' }).click();
    await expect(menu).toBeVisible();
    await expect(menu.getByTestId('areaSwitchInMenu')).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Home' })).toHaveAttribute('aria-current', 'page');
    await expect(menu.getByRole('link', { name: 'Classes and events' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Show the menu' })).toBeHidden();

    await page.getByRole('link', { name: 'Hide the menu' }).click();
    await expect(menu).toBeHidden();
}

test('on a phone the menu opens as a sheet under the header with the switch first', async ({ page }) => {
    await openPage(page, '/components/shell/member');
    await openAndCloseTheSheet(page);
});

/**
 * Open the account menu of the kit's member shell and see its list as a sheet at the foot of the screen.
 *
 * @param {import('@playwright/test').Page} page The page, on a phone.
 * @returns {Promise<import('@playwright/test').Locator>} The menu.
 */
async function openTheAccountSheet(page) {
    const menu = page.getByTestId('accountMenu');
    await menu.locator('summary').click();
    const list = menu.locator('.dropdown-menu');
    await expect(list).toBeVisible();
    await expect(list).toHaveAttribute('data-mh-sheet-title', 'Your account');
    const viewport = page.viewportSize();
    const box = await list.boundingBox();
    expect(box?.width, 'the sheet is the screen\'s whole width').toBe(viewport?.width);
    expect(Math.round((box?.y ?? 0) + (box?.height ?? 0)), 'the sheet stands on the foot of the screen').toBe(viewport?.height);
    return menu;
}

test('on a phone a dropdown opens as a sheet from the foot of the screen and closes by Cancel, the backdrop, Escape and a turn past the breakpoint', async ({ page }) => {
    await openPage(page, '/components/shell/member');

    const menu = await openTheAccountSheet(page);
    await menu.getByRole('button', { name: 'Cancel' }).click();
    await expect(menu.locator('.dropdown-menu')).toBeHidden();
    await expect(menu.locator('summary'), 'Cancel gives the focus back to the button').toBeFocused();
    await expect(menu.getByRole('button', { name: 'Cancel' }), 'Cancel goes with the sheet').toHaveCount(0);

    await openTheAccountSheet(page);
    await page.mouse.click(10, (page.viewportSize()?.height ?? 0) / 4);
    await expect(menu.locator('.dropdown-menu'), 'a press on the backdrop closes it').toBeHidden();

    await openTheAccountSheet(page);
    await page.keyboard.press('Escape');
    await expect(menu.locator('.dropdown-menu')).toBeHidden();

    await openTheAccountSheet(page);
    const phone = page.viewportSize();
    await page.setViewportSize({ width: 800, height: phone?.height ?? 800 });
    await expect(menu.locator('.dropdown-menu'), 'turned past the breakpoint it closes').toBeHidden();
    await menu.locator('summary').click();
    await expect(menu.getByRole('button', { name: 'Cancel' }), 'opened again it is the popover').toHaveCount(0);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the menu still opens and closes, and a group still opens', async ({ page }) => {
        await page.goto('/components/shell/member');
        await openAndCloseTheSheet(page);

        await page.getByRole('link', { name: 'Show the menu' }).click();
        const menu = page.getByTestId('portalNavigation');
        await menu.locator('summary', { hasText: 'Membership' }).click();
        await expect(menu.getByRole('link', { name: 'Account' })).toBeVisible();
    });

    test('a dropdown still opens as a sheet, with no Cancel, and its button closes it', async ({ page }) => {
        await page.goto('/components/shell/member');

        const menu = await openTheAccountSheet(page);
        await expect(menu.getByRole('button', { name: 'Cancel' })).toHaveCount(0);
        await menu.locator('summary').click();
        await expect(menu.locator('.dropdown-menu')).toBeHidden();
    });
});

test('a table stacks its rows on a phone, each cell under its heading, a minor cell left out', async ({ page }) => {
    await openPage(page, '/components/lists/portal');

    const table = page.getByTestId('stackingTable');
    await expect(table.getByText('Sample Person')).toBeVisible();
    await expect(table.getByText(/Prefers to be reached by email/)).toBeHidden();
    const cell = table.getByText('First plan');
    await expect(cell).toHaveAttribute('data-label', 'Plan');
    expect(await cell.evaluate((element) => getComputedStyle(element).display), 'the cell is a line of its row').toBe('block');
    expect(await cell.evaluate((element) => getComputedStyle(element, '::before').content), 'the line says its heading').toBe('"Plan: "');
});

test('the calendar on a phone is a list by day with no month beside it', async ({ page }) => {
    await openPage(page, '/components/calendar/portal');

    const calendar = page.getByTestId('sampleCalendar');
    await expect(calendar.getByRole('link', { name: /Introduction to welding/ })).toBeVisible();
    await expect(calendar.getByRole('link', { name: 'Free', exact: true })).toBeVisible();
    await expect(calendar.getByRole('heading', { name: /^[A-Z][a-z]+ \d{4}$/ }), 'the month, whose heading names its year, is not drawn').toBeHidden();
});

test('the gallery wraps its thumbnails within a phone\'s width and a thumbnail opens in the modal', async ({ page }) => {
    await openPage(page, '/components/cards/portal');

    const gallery = page.getByTestId('sampleGallery');
    const pictures = gallery.getByTestId('galleryPicture');
    await expect(pictures).toHaveCount(5);
    const width = await page.evaluate(() => document.documentElement.clientWidth);
    for (const box of await pictures.evaluateAll((links) => links.map((link) => link.getBoundingClientRect().right))) {
        expect(box, 'each thumbnail stands within the screen').toBeLessThanOrEqual(width);
    }
    await expect(pictures.first().getByRole('img', { name: 'Sample picture 1' })).toHaveAttribute('loading', 'lazy');

    await pictures.first().click();
    await expect(page.locator('dialog[data-mh-modal][open]')).toBeVisible();
});
