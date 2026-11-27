// Buying an item in the member's Store (docs/design.md POR-20, SVC-2, W-20), on a phone: an admin, in a
// browser of their own, adds an item with one unit; the member opens the Store from the menu, sees it with
// its prices and its free unit, and opens the page that buys it by the month, which shows what it charges
// now before any press. The member has no saved card, so the page offers to save one first; the press goes
// on to the checkout page, whose way back leads to the page that buys it. Nothing here moves money.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../../admin/adminSession.js';
import { openPortalMenu, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('a member with no saved card is sent to save one and brought back to buy an item', async ({ page, request, newContext }) => {
    const word = ownWord('Pt');
    const name = `Tote ${word}`;
    const admin = await (await newContext()).newPage();
    await signInAsAdmin(admin, request, { fixture: 'adminScreens', method: 'admin', path: '/admin/services/new' });
    await admin.getByLabel('Name').fill(name);
    await admin.getByLabel('Price by the month').fill('5.00');
    await admin.getByLabel('Currency').fill('USD');
    await admin.getByLabel('Grace, in days').fill('14');
    await admin.getByLabel('It hands out numbered units').check();
    await admin.getByRole('button', { name: 'Add the service' }).click();
    await admin.getByTestId('itemRow').filter({ hasText: name }).getByTestId('itemUnits').click();
    await admin.getByTestId('addUnit').click();
    await admin.getByLabel('Number').fill(word.slice(-6));
    await admin.getByLabel('Where it is').fill('Rack C');
    await admin.getByRole('button', { name: 'Add the unit' }).click();
    await expect(admin.getByTestId('notices').getByTestId('notice')).toContainText('It is free.');

    await signInAsPortalMember(page, request);
    await openPortalMenu(page);
    await page.getByTestId('portalNavigation').getByRole('link', { name: 'Store', exact: true }).click();
    await openPortalPage(page, '/portal/store');
    await expect(page.getByTestId('recurring')).toBeVisible();
    const offered = page.getByTestId('storeItems').getByTestId('storeEntry').filter({ hasText: name });
    await expect(offered.getByTestId('storeFree')).toHaveText('1 of 1 free');
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);

    await offered.getByRole('link', { name: 'Buy for $5.00 a month' }).click();
    await expect(page.getByTestId('buyPrice')).toHaveText('$5.00 a month');
    await expect(page.getByTestId('buyTotal')).toHaveText(/^\$\d+\.\d\d$/);
    await expect(page.getByTestId('buyNoCard')).toBeVisible();
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
    const buyPage = new URL(page.url()).pathname;

    await page.getByTestId('buySaveCardForm').getByRole('button', { name: 'Save a card' }).click();
    await expect(page).toHaveURL(/\/checkout\/[A-Za-z0-9]{22,64}$/);
    await page.getByRole('link', { name: 'Back to the Store' }).first().click();
    await expect(page).toHaveURL(new RegExp(`${buyPage}$`));
    await expect(page.getByTestId('buyPrice')).toHaveText('$5.00 a month');
});
