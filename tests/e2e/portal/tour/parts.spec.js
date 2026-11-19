// The guided tour's parts on the kit's page (/components/tour), on a phone 360 pixels wide: the sample
// tour starts by itself the first time, passes the accessibility check on an open step and fits 360
// pixels, and is walked through to Done with no breach of the content security policy, which the watch
// fails on. It shows four of its six steps, since one names a control the page does not draw and one a
// control drawn hidden. The lit control cannot be pressed, and a press on the dimmed page does nothing.
// The arrow keys step and Escape closes. That it was taken is kept in the browser by its name and version: it does not start again,
// the "?" button starts it, and a browser that took an earlier version is shown it again. The component
// page offers it until Not now is pressed.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { smokeTest } from '../../helpers/smoke.js';
import { expect, test } from '../../helpers/watch.js';

/** The kit's page with the sample tour. */
const PAGE = '/components/tour';

/** What the browser keeps for the sample tour, and the version the page declares. */
const KEPT = 'mhTour.kitSample';
const VERSION = '2';

/** The popover is drawn at once, so the checks read it as it stands. */
test.use({ reducedMotion: 'reduce' });

/**
 * The open step's popover.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {import('@playwright/test').Locator}
 */
const popover = (page) => page.getByRole('dialog');

/**
 * Keep the given version of the sample tour as taken before any script of the page runs.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} version The version kept.
 */
const keptBefore = (page, version) => page.addInitScript(([key, value]) => window.localStorage.setItem(key, value), [KEPT, version]);

smokeTest('the tour\'s page passes the accessibility check with its first step open, fits 360 pixels, carries the policy, sets one cookie and logs nothing', PAGE);

test('the tour starts by itself, shows four steps in order, fits 360 pixels on every step, and ends with Done', async ({ page }) => {
    await openPage(page, PAGE);

    const open = popover(page);
    await expect(open).toBeVisible();
    await expect(open).toContainText('A sample tour');
    await expect(open).toContainText('Each step lights one control of the form below.');
    await expect(open).toContainText('1 of 4');
    await expect(open.getByRole('button', { name: 'Back' })).toBeVisible();

    const steps = [['Name', '2 of 4'], ['How long it is kept', '3 of 4'], ['Save', '4 of 4']];
    for (const [title, place] of steps) {
        await open.getByRole('button', { name: 'Next' }).click();
        await expect(open).toContainText(title);
        await expect(open).toContainText(place);
        await expect(open).not.toContainText('Notes');
        await expect(open).not.toContainText('Reset');
        const box = await open.boundingBox();
        expect(box.x, 'the popover starts on the screen').toBeGreaterThanOrEqual(0);
        expect(box.x + box.width, 'the popover ends on the screen').toBeLessThanOrEqual(NARROWEST);
        await checkNoSidewaysScroll(page);
    }

    await open.getByRole('button', { name: 'Back' }).click();
    await expect(open).toContainText('3 of 4');
    await open.getByRole('button', { name: 'Next' }).click();
    await open.getByRole('button', { name: 'Done' }).click();
    await expect(open).toBeHidden();
    expect(await page.evaluate((key) => window.localStorage.getItem(key), KEPT)).toBe(VERSION);
});

test('a step whose control is in the page and not displayed is left out, and Save is the last step', async ({ page }) => {
    await openPage(page, PAGE);
    const open = popover(page);
    await expect(page.locator('[data-mh-tour-target="sampleReset"]')).toBeAttached();
    await expect(page.locator('[data-mh-tour-target="sampleReset"]')).toBeHidden();

    for (let step = 1; step < 4; step += 1) {
        await open.getByRole('button', { name: 'Next' }).click();
    }
    await expect(open).toContainText('Save');
    await expect(open).toContainText('4 of 4');
    await expect(open.getByRole('button', { name: 'Done' })).toBeVisible();
    await expect(open).not.toContainText('Reset');
});

test('an open step that lights a control passes the accessibility check', async ({ page }) => {
    await openPage(page, PAGE);
    await popover(page).getByRole('button', { name: 'Next' }).click();
    await expect(popover(page)).toContainText('2 of 4');

    await checkAccessibility(page);
});

test('during the tour the lit control cannot be pressed and a press on the dimmed page does nothing', async ({ page }) => {
    await openPage(page, PAGE);
    const open = popover(page);
    await open.getByRole('button', { name: 'Next' }).click();
    await expect(open).toContainText('2 of 4');

    const field = await page.locator('#tourSample-name').boundingBox();
    await page.mouse.click(field.x + field.width / 2, field.y + field.height / 2);
    await expect(page.locator('#tourSample-name')).not.toBeFocused();
    await expect(open).toContainText('2 of 4');

    await page.mouse.click(4, page.viewportSize().height - 4);
    await expect(open).toBeVisible();
    await expect(open).toContainText('2 of 4');

    await open.getByRole('button', { name: 'Next' }).click();
    await open.getByRole('button', { name: 'Next' }).click();
    await expect(open).toContainText('4 of 4');
    const save = await page.locator('[data-mh-tour-target="sampleSave"]').boundingBox();
    await page.mouse.click(save.x + save.width / 2, save.y + save.height / 2);
    await expect(open).toContainText('4 of 4');
    await expect(page).toHaveURL(new RegExp(`${PAGE}$`));
});

test('the arrow keys step through the tour and Escape closes it', async ({ page }) => {
    await openPage(page, PAGE);
    const open = popover(page);
    await expect(open).toContainText('1 of 4');

    await page.keyboard.press('ArrowRight');
    await expect(open).toContainText('2 of 4');
    await page.keyboard.press('ArrowRight');
    await expect(open).toContainText('3 of 4');
    await page.keyboard.press('ArrowLeft');
    await expect(open).toContainText('2 of 4');
    await page.keyboard.press('Escape');
    await expect(open).toBeHidden();
});

test('a tour taken is not started again, the "?" button starts it, and a raised version starts it by itself', async ({ page }) => {
    await openPage(page, PAGE);
    await expect(popover(page)).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(popover(page)).toBeHidden();

    await page.reload();
    await expect(page.getByTestId('tourStart')).toBeVisible();
    await expect(popover(page)).toBeHidden();
    expect(await page.evaluate((key) => window.localStorage.getItem(key), KEPT)).toBe(VERSION);

    await page.getByTestId('tourStart').click();
    await expect(popover(page)).toContainText('1 of 4');
});

test('a browser that took an earlier version is shown the tour again', async ({ page }) => {
    await keptBefore(page, '1');
    await page.goto(PAGE);

    await expect(popover(page)).toContainText('1 of 4');
    expect(await page.evaluate((key) => window.localStorage.getItem(key), KEPT)).toBe(VERSION);
});

test('a browser that took this version is not shown it by itself', async ({ page }) => {
    await keptBefore(page, VERSION);
    await page.goto(PAGE);

    await expect(page.getByTestId('tourStart')).toBeVisible();
    await expect(popover(page)).toBeHidden();
});

test('the component page offers the tour until Not now is pressed, and Take the tour leads to it', async ({ page }) => {
    await openPage(page, '/components/portal');
    const offer = page.getByTestId('tourOffer');
    await expect(offer).toBeVisible();
    await expect(offer.getByRole('link', { name: 'Take the tour' })).toHaveAttribute('href', new RegExp(`${PAGE}$`));

    await offer.getByRole('button', { name: 'Not now' }).click();
    await expect(offer).toBeHidden();
    await page.reload();
    await expect(page.getByTestId('tourOffer')).toBeHidden();
});
