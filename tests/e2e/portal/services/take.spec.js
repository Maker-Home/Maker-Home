// Taking a service in the portal (docs/design.md POR-6, SVC-2, W-20), on a phone: an admin, in a browser of
// their own, adds a service with one unit; the member opens Services from the menu, sees it with its prices
// and its free unit, and opens the page that takes it by the month, which shows what it charges now before
// any press. The member has no saved card, so the page offers to save one first; the press goes on to the
// checkout page, whose way back leads to the page that takes it. Nothing here moves money.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../../admin/adminSession.js';
import { openPortalMenu, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('a member with no saved card is sent to save one and brought back to take a service', async ({ page, request, newContext }) => {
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
    await admin.getByTestId('serviceRow').filter({ hasText: name }).getByTestId('serviceUnits').click();
    await admin.getByTestId('addUnit').click();
    await admin.getByLabel('Number').fill(word.slice(-6));
    await admin.getByLabel('Where it is').fill('Rack C');
    await admin.getByRole('button', { name: 'Add the unit' }).click();
    await expect(admin.getByTestId('done')).toContainText('It is free.');

    await signInAsPortalMember(page, request);
    await openPortalMenu(page);
    await page.getByTestId('portalNavigation').getByRole('link', { name: 'Services', exact: true }).click();
    await openPortalPage(page, '/portal/services');
    const offered = page.getByTestId('offeredService').filter({ hasText: name });
    await expect(offered.getByTestId('offeredFree')).toHaveText('1 of 1 free');
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);

    await offered.getByRole('link', { name: 'Take it for $5.00 a month' }).click();
    await expect(page.getByTestId('takePrice')).toHaveText('$5.00 a month');
    await expect(page.getByTestId('takeTotal')).toHaveText(/^\$\d+\.\d\d$/);
    await expect(page.getByTestId('takeNoCard')).toBeVisible();
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
    const takePage = new URL(page.url()).pathname;

    await page.getByTestId('takeSaveCardForm').getByRole('button', { name: 'Save a card' }).click();
    await expect(page).toHaveURL(/\/checkout\/[A-Za-z0-9]{22,64}$/);
    await page.getByRole('link', { name: 'Back to the service' }).first().click();
    await expect(page).toHaveURL(new RegExp(`${takePage}$`));
    await expect(page.getByTestId('takePrice')).toHaveText('$5.00 a month');
});
