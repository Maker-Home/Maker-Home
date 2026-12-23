// The member's home, on a phone and on a wide screen (`docs/requirements/portal.md`, POR-1, POR-6, POR-19): the
// calendar at the centre, and no membership card. A membership in good standing draws no warning at its
// top, at either width, and a member with no role sees no admin card and no word of the admin pages but
// the account menu's Developer group.

import { checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openPortalPage } from '../shell/portalPages.js';

/** A wide screen, where the cards stand beside the calendar. */
const WIDE = { width: 1440, height: 900 };

test('a member in good standing sees no warning at the top, the calendar and no admin card, on a phone and on a wide screen', async ({ page }) => {
    await openPortalPage(page, '/portal');

    await expect(page.getByTestId('standing')).toHaveCount(0);
    await expect(page.getByTestId('calendar').getByRole('heading', { name: 'Upcoming' })).toBeVisible();
    await expect(page.getByTestId('adminCard')).toHaveCount(0);
    // The account menu's Developer group, which everyone signed in has, is the one place a link to an
    // /admin address stands (`docs/reference/architecture.md`).
    await expect(page.locator('a[href*="/admin"]:not([data-testid="accountDeveloper"] a)')).toHaveCount(0);

    await page.setViewportSize(WIDE);
    await page.reload();
    await checkNoSidewaysScroll(page);
    await expect(page.getByTestId('standing')).toHaveCount(0);
    await expect(page.getByTestId('calendar').getByRole('heading', { name: 'Upcoming' })).toBeVisible();
});
