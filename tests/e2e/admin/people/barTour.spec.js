// The guided tour of the bar over the list of people (docs/design.md POR-21, ADM-1), on a wide screen, for
// an admin of its own who has not taken it: it starts by itself the first time the browser opens the
// list, and the "?" button starts it again. A step whose control is not displayed is left out: Clear all
// is not drawn while nothing is set, so its step is left out. The last step, Save view, lights Views,
// since the tour opens no menu. The watch fails any breach of the content security policy.

import { NO_STATE } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for, with the bar's tour left to start by itself. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', barTour: true };

/** The list with the bar. */
const PEOPLE = '/admin/people';

/** A wide screen, where the filters stand in the bar's row. */
const WIDE = { width: 1280, height: 800 };

/** The popover is drawn at once, so the checks read it as it stands. */
test.use({ reducedMotion: 'reduce', storageState: NO_STATE });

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

test('on a wide screen the last step lights Views', async ({ page, request }) => {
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
