// A person's Activity section on a phone (docs/design.md ADM-2): an admin opens the sample set's people, finds a
// sample member with more activity than one page holds, switches to Activity from their page, narrows the
// list to Payments, goes back to All, and goes to the older lines. The page is not loaded again, the
// address carries the type and then the cursor, and nothing scrolls sideways. The words of each line, the
// links to the records and the types offered are the frontend's feature tests' (PersonActivityTabTest).
// The spec changes nothing.

import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** How many people of the list's first page are looked at for one with older activity. */
const LOOKED_AT = 25;

test.use({ viewport: { width: 360, height: 800 } });

/**
 * The address of the first person on the people list's first page whose Activity section has older lines,
 * or null where none has.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string|null>} The person's page, without the section.
 */
async function personWithOlderActivity(page) {
    await openPage(page, '/admin/people');
    const links = await page.getByTestId('people').locator('a[href*="/admin/people/"]').evaluateAll(
        (anchors) => [...new Set(anchors.map((anchor) => new URL(anchor.href).pathname))],
    );
    for (const address of links.filter((path) => /^\/admin\/people\/[A-Za-z0-9]+$/.test(path)).slice(0, LOOKED_AT)) {
        await openPage(page, `${address}#activity`);
        if (await page.getByTestId('activity').getByTestId('activityOlder').count() > 0) {
            return address;
        }
    }
    return null;
}

test('an admin narrows a sample member\'s activity to payments and goes to the older lines', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const address = await personWithOlderActivity(page);
    expect(address, 'A sample member has more activity than one page holds.').not.toBeNull();

    await openPage(page, address);
    await page.getByRole('navigation', { name: 'Sections of this page' }).getByRole('link', { name: 'Activity' }).click();
    await expect(page).toHaveURL(new RegExp(`${address}\#activity$`));
    const card = page.getByTestId('activity');
    await expect(card.getByTestId('activityLine')).toHaveCount(50);
    const firstOfFirstPage = await card.getByTestId('activityLine').first().innerText();
    await checkNoSidewaysScroll(page);

    await page.evaluate(() => { window.mhSamePage = true; });
    const types = card.getByTestId('activityTypes');
    await types.getByRole('link', { name: 'Payments' }).click();
    await expect(page).toHaveURL(new RegExp(`${address}/activity\\?types=payment$`));
    await expect(types.getByRole('link', { name: 'Payments' })).toHaveAttribute('aria-current', 'true');
    for (const line of await card.getByTestId('activityLine').allInnerTexts()) {
        expect(line).toMatch(/Payment|Refund/);
    }
    await checkNoSidewaysScroll(page);

    await types.getByRole('link', { name: 'All' }).click();
    await expect(page).toHaveURL(new RegExp(`${address}\#activity$`));
    await card.getByTestId('activityOlder').click();
    await expect(page).toHaveURL(/[?&]activityCursor=/);
    await expect(card.getByTestId('activityLine').first()).not.toHaveText(firstOfFirstPage);
    expect(await page.evaluate(() => window.mhSamePage === true), 'The page was not loaded again.').toBe(true);
    await checkNoSidewaysScroll(page);
});
