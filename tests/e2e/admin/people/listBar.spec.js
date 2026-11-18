// The bar over the list of people and stepping from a person's page (docs/design.md ADM-1), at 360
// pixels: the filters fold under Filters and open from it, showing the four shown from the start, not
// set; a built-in view opens in two presses and names itself on the Views button; and a person opened
// from a searched list steps forward and back with the place in the list, and returns to the list as it
// stood. The page never scrolls sideways and passes the accessibility check. The same with script off,
// since every choice and every step is a link the server drew.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/**
 * Make three people whose names share a word of the spec's own, so a search for it lists exactly them.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @returns {Promise<string>} The word.
 */
async function threePeople(request) {
    const word = ownWord('Stepped');
    for (const name of [`${word} Ada`, `${word} Bo`, `${word} Cy`]) {
        await runFixture(request, 'adminScreens', 'personNamed', { name });
    }
    return word;
}

for (const javaScriptEnabled of [true, false]) {
    test.describe(javaScriptEnabled ? 'with script' : 'with script off', () => {
        test.use({ javaScriptEnabled, viewport: { width: NARROWEST, height: 740 } });

        test('the filters fold under Filters, and a built-in view opens in two presses', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);

            await openPage(page, '/admin/people');
            const bar = page.getByTestId('listBar');
            await expect(bar.getByTestId('pill-standing')).toBeHidden();
            await bar.getByRole('link', { name: 'Filters' }).click();
            for (const label of ['Standing', 'Plan', 'Suspended', 'Can sign in']) {
                await expect(bar.locator('summary.mh-pill', { hasText: label }).first()).toBeVisible();
            }
            await checkNoSidewaysScroll(page);

            await bar.getByTestId('views').locator('summary').click();
            await bar.getByTestId('views').getByRole('link', { name: 'Lapsed' }).click();
            await expect(page).toHaveURL(/\/admin\/people\?standing=lapsed$/);
            await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Lapsed');
            await expect(page.getByTestId('pill-standing').locator('summary')).toHaveText('Standing: Lapsed');
            await checkNoSidewaysScroll(page);
            await checkAccessibility(page);
        });

        test('a person opened from the list steps forward and back and returns to the list', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);
            const word = await threePeople(request);

            await openPage(page, `/admin/people?search=${word}&sort=name`);
            const list = new URL(page.url());
            await page.getByTestId('people').getByRole('link', { name: `${word} Ada` }).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(`${word} Ada`);
            const stepping = page.getByTestId('stepping');
            await expect(stepping.getByTestId('place')).toHaveText('1 of 3');
            await checkNoSidewaysScroll(page);

            await stepping.getByRole('link', { name: /^Next/ }).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(`${word} Bo`);
            await expect(page.getByTestId('stepping').getByTestId('place')).toHaveText('2 of 3');
            await page.getByTestId('stepping').getByRole('link', { name: /^Previous/ }).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(`${word} Ada`);
            await checkAccessibility(page);

            await page.getByTestId('stepping').getByRole('link', { name: 'Back to the list' }).click();
            expect(new URL(page.url()).search).toBe(list.search);
            await expect(page.getByTestId('people').getByRole('link')).toHaveCount(3);
        });
    });
}
