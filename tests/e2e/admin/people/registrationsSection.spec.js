// A person's Registrations section on a phone (docs/design.md ADM-2, EVT-7): an admin opens the sample set's
// people, finds a sample member with more registrations than one page holds, switches to Registrations
// from their page, and pages to the older ones. The page is not loaded again, the address carries the
// registrations' cursor, and the first page is one press back. The order, the words of each status and
// attendance, and the No-shows card under them are the frontend's feature tests'
// (PersonRegistrationsTabTest). The spec changes nothing.

import { checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** How many people of the list's first page are looked at for one with a second page of registrations. */
const LOOKED_AT = 25;

test.use({ viewport: { width: 390, height: 844 } });

/**
 * The address of the first person on the people list's first page whose Registrations section has a second
 * page, or null where none has.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string|null>} The person's page, without the section.
 */
async function personWithOlderRegistrations(page) {
    await openPage(page, '/admin/people');
    const links = await page.getByTestId('people').locator('a[href*="/admin/people/"]').evaluateAll(
        (anchors) => [...new Set(anchors.map((anchor) => new URL(anchor.href).pathname))],
    );
    for (const address of links.filter((path) => /^\/admin\/people\/[A-Za-z0-9]+$/.test(path)).slice(0, LOOKED_AT)) {
        await openPage(page, `${address}#registrations`);
        if (await page.getByTestId('registrations').getByTestId('nextPage').count() > 0) {
            return address;
        }
    }
    return null;
}

test('an admin pages to a sample member\'s older registrations on their Registrations section', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const address = await personWithOlderRegistrations(page);
    expect(address, 'A sample member has more registrations than one page holds.').not.toBeNull();

    await openPage(page, address);
    await page.getByRole('navigation', { name: 'Sections of this page' }).getByRole('link', { name: 'Registrations' }).click();
    await expect(page).toHaveURL(new RegExp(`${address}\#registrations$`));
    const card = page.getByTestId('registrations');
    await expect(card.getByTestId('registration')).toHaveCount(10);
    const firstOfFirstPage = await card.getByTestId('registration').first().innerText();
    await checkNoSidewaysScroll(page);

    await page.evaluate(() => { window.mhSamePage = true; });
    await card.getByTestId('nextPage').click();
    await expect(page).toHaveURL(/[?&]registrationsCursor=/);
    await expect(card.getByTestId('registration').first()).not.toHaveText(firstOfFirstPage);
    expect(await page.evaluate(() => window.mhSamePage === true), 'The page was not loaded again.').toBe(true);
    await checkNoSidewaysScroll(page);

    await card.getByRole('link', { name: 'First page' }).click();
    await expect(page).toHaveURL(new RegExp(`${address}\#registrations$`));
    await expect(card.getByTestId('registration').first()).toHaveText(firstOfFirstPage);
});
