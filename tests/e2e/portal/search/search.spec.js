// Search in the member's area (docs/design.md D212), on a phone: the header holds the magnifier in place of
// the box, which opens the search bar under the header, whose Enter opens the member's results page; that
// page holds the box at full width, and words sent from it find
// the member's own menu entries under "Go to", which answers whether or not the stage has a search
// plugin in use. Nothing on the page leads into the admin's area.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('the header leads a member to the results page, whose box finds the member\'s own pages', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal');
    await openPortalPage(page, '/portal');

    await expect(page.getByTestId('searchBox')).toBeHidden();
    await page.getByTestId('searchButton').click();
    const barField = page.getByTestId('searchBar').getByRole('combobox', { name: 'Search' });
    await expect(barField).toBeFocused();
    await barField.press('Enter');
    await expect(page).toHaveURL(/\/portal\/search(\?search=)?$/);
    await page.getByTestId('searchPageBox').getByRole('searchbox', { name: 'Search', exact: true }).fill('profile');
    await page.getByRole('button', { name: 'Search' }).click();

    await expect(page).toHaveURL(/\/portal\/search\?search=profile$/);
    const goTo = page.getByTestId('searchResults').getByTestId('goToLine');
    await expect(goTo.filter({ hasText: 'Profile' })).toHaveCount(1);
    await expect(page.getByTestId('searchResults').locator('a[href*="/admin"]')).toHaveCount(0);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    await goTo.filter({ hasText: 'Profile' }).click();
    await expect(page).toHaveURL(/\/portal\/profile$/);
});
