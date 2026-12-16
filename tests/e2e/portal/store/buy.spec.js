// Buying an item in the member's Store (docs/design.md POR-20, SVC-2, W-20), on a phone: the item fixture
// makes an item offered by the month with one unit; the member opens the Store from the menu, sees its tile
// with its free unit, opens the item's page and from it the page that buys it by the month, which shows what it charges
// now before any press. The member has no saved card, so the page offers to save one first; the press goes
// on to the checkout page, whose way back leads to the page that buys it. Nothing here moves money.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { ID, idPattern } from '../../helpers/ids.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openPortalMenu, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

test('a member with no saved card is sent to save one and brought back to buy an item', async ({ page, request }) => {
    const { name } = await runFixture(request, 'item', 'monthlyWithAUnit', { monthly: 500 });

    await signInAsPortalMember(page, request);
    await openPortalMenu(page);
    await page.getByTestId('portalNavigation').getByRole('link', { name: 'Store', exact: true }).click();
    await openPortalPage(page, '/portal/store');
    await expect(page.getByTestId('recurring')).toBeVisible();
    const tile = page.getByTestId('storeItems').getByTestId('itemTile').filter({ hasText: name });
    await expect(tile.getByTestId('tileUnits')).toHaveText('1 of 1 free');
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);

    await tile.click();
    await expect(page.getByTestId('storeFree')).toHaveText('1 of 1 free');
    await page.getByTestId('storeBuying').getByRole('link', { name: 'Buy for $5.00 a month' }).click();
    await expect(page.getByTestId('buyPrice')).toHaveText('$5.00 a month');
    await expect(page.getByTestId('buyTotal')).toHaveText(/^\$\d+\.\d\d$/);
    await expect(page.getByTestId('buyNoCard')).toBeVisible();
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
    const buyPage = new URL(page.url()).pathname;

    await page.getByTestId('buySaveCardForm').getByRole('button', { name: 'Add card' }).click();
    await expect(page).toHaveURL(idPattern('\\/checkout\\/', ID, '$'));
    await page.getByRole('link', { name: 'Back to the Store' }).first().click();
    await expect(page).toHaveURL(new RegExp(`${buyPage}$`));
    await expect(page.getByTestId('buyPrice')).toHaveText('$5.00 a month');
});
