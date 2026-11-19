// The guided tour of the bar over the list of people (docs/design.md POR-21, ADM-1): it starts by
// itself the first time the browser opens the list, and not again; the "?" button starts it. A step
// whose control is not displayed is left out: on a wide screen there is no Filters step, and at 360
// pixels, while the filters are folded under Filters, Filters and Sort are shown and A filter and Add
// filter are not. Clear all is not drawn while nothing is set, so its step is left out too. The last step,
// Save view, lights Views, since the tour opens no menu. The watch fails any breach of the content
// security policy.

import { NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for, with the bar's tour left to start by itself. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', barTour: true };

/** The list with the bar. */
const PEOPLE = '/admin/people';

/** A wide screen, where the filters stand in the bar's row. */
const WIDE = { width: 1280, height: 800 };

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
 * Walk the open tour to its end, reading each step's title, and close it with Done.
 *
 * @param {import('@playwright/test').Page} page The page, with the tour open on its first step.
 * @returns {Promise<string[]>} The titles, in order.
 */
async function titles(page) {
    const open = popover(page);
    const seen = [];
    for (;;) {
        seen.push((await open.locator('.driver-popover-title').textContent()).trim());
        const done = open.getByRole('button', { name: 'Done' });
        if (await done.isVisible()) {
            await done.click();
            break;
        }
        await open.getByRole('button', { name: 'Next' }).click();
    }
    await expect(open).toBeHidden();
    return seen;
}

test('the tour starts by itself once, and the "?" button starts it again', async ({ page, request }) => {
    await page.setViewportSize(WIDE);
    await signInAsAdmin(page, request, AS_ADMIN);

    await page.goto(PEOPLE);
    await expect(popover(page)).toContainText('Views');
    await expect(popover(page)).toContainText('1 of 7');
    await page.keyboard.press('Escape');
    await expect(popover(page)).toBeHidden();

    await page.reload();
    await expect(page.getByTestId('listBar').getByTestId('tourStart')).toBeVisible();
    await expect(popover(page)).toBeHidden();

    await page.getByTestId('listBar').getByTestId('tourStart').click();
    await expect(popover(page)).toContainText('1 of 7');
});

test('on a wide screen there is no Filters step, and the last step lights Views', async ({ page, request }) => {
    await page.setViewportSize(WIDE);
    await signInAsAdmin(page, request, AS_ADMIN);
    await page.goto(PEOPLE);
    await expect(popover(page)).toBeVisible();

    const open = popover(page);
    for (let step = 1; step < 7; step += 1) {
        await open.getByRole('button', { name: 'Next' }).click();
    }
    await expect(open).toContainText('Save view');
    await expect(open).toContainText('7 of 7');
    await expect(page.getByTestId('views')).toHaveClass(/driver-active-element/);

    await open.getByRole('button', { name: 'Done' }).click();
    await page.getByTestId('listBar').getByTestId('tourStart').click();
    expect(await titles(page)).toEqual(['Views', 'Search', 'A filter', 'Add filter', 'Apply', 'Sort', 'Save view']);
});

test('at 360 pixels Filters is shown and the steps folded under it are not', async ({ page, request }) => {
    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await signInAsAdmin(page, request, AS_ADMIN);
    await page.goto(PEOPLE);
    await expect(popover(page)).toContainText('1 of 6');

    expect(await titles(page)).toEqual(['Views', 'Search', 'Filters', 'Apply', 'Sort', 'Save view']);

    await page.getByTestId('listBar').getByTestId('tourStart').click();
    const open = popover(page);
    for (let step = 1; step < 6; step += 1) {
        await open.getByRole('button', { name: 'Next' }).click();
    }
    await expect(open).toContainText('Save view');
    await expect(page.getByTestId('views')).toHaveClass(/driver-active-element/);
});
