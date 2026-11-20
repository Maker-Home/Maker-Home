// Stepping through a search's results from a person's page (docs/design.md ADM-1, D212), at 360 pixels:
// the admin searches for a word four people share, opens the second person found, presses Next twice,
// to the last, where Next is drawn disabled, and returns by Back to the group's page of lines. Each step
// is a link the server drew, so the same holds with script off. Where the stage has no search engine the
// results page says so, and the spec has nothing to step through.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

for (const javaScriptEnabled of [true, false]) {
    test.describe(javaScriptEnabled ? 'with script' : 'with script off', () => {
        test.use({ javaScriptEnabled, viewport: { width: NARROWEST, height: 740 } });

        test('a person opened from a search steps through the results and returns to the search', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);
            const word = ownWord('Searched');
            for (const name of [`${word} Ada`, `${word} Bo`, `${word} Cy`, `${word} Di`]) {
                await runFixture(request, 'adminScreens', 'personNamed', { name });
            }

            await openPage(page, `/admin/search/people?search=${word}`);
            test.skip(await page.getByTestId('searchUnavailable').count() > 0, 'The stage has no search engine.');
            const search = new URL(page.url());
            const lines = page.getByTestId('searchGroup').getByTestId('searchResult');
            await expect(lines).toHaveCount(4);
            const second = (await lines.nth(1).locator('.mh-search__title').innerText()).trim();
            const third = (await lines.nth(2).locator('.mh-search__title').innerText()).trim();
            const fourth = (await lines.nth(3).locator('.mh-search__title').innerText()).trim();
            await lines.nth(1).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(second);
            const stepping = page.getByTestId('stepping');
            await expect(stepping.locator('.btn').first()).toHaveText('Back');
            await expect(stepping.getByTestId('place')).toHaveCount(0);
            await checkNoSidewaysScroll(page);

            await stepping.getByRole('link', { name: /^Next/ }).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(third);
            await page.getByTestId('stepping').getByRole('link', { name: /^Next/ }).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(fourth);
            await expect(page.getByTestId('stepping').getByTestId('next')).toHaveAttribute('aria-disabled', 'true');
            await expect(page.getByTestId('stepping').getByRole('link', { name: /^Next/ })).toHaveCount(0);

            await page.getByTestId('stepping').getByRole('link', { name: 'Back' }).click();
            expect(new URL(page.url()).pathname).toBe(search.pathname);
            expect(new URL(page.url()).search).toBe(search.search);
            await expect(page.getByTestId('searchGroup').getByTestId('searchResult')).toHaveCount(4);
        });
    });
}
