// A person's page is one page in tabs under its head (resources/views/admin/people/show.blade.php,
// public/assets/recordHead.js): on a sample person's page every section is in the page when it opens, one
// shown at a time, Overview first; each tab of the head shows its section without loading the page, the
// address keeps the page's own with the tab's fragment, the open tab is selected, the head stays the same
// node, and a reload opens the tab the address names. With script off each tab jumps to its section.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The sections of a person's page, in order, each with its id. */
const SECTIONS = [
    { name: 'Overview', id: 'overview' },
    { name: 'Billing', id: 'billing' },
    { name: 'Access', id: 'access' },
    { name: 'Events', id: 'registrations' },
    { name: 'Messages', id: 'messages' },
    { name: 'Details', id: 'details' },
    { name: 'Account', id: 'account' },
    { name: 'Activity', id: 'activity' },
];

/**
 * Make a sample person and open their page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @returns {Promise<string>} The address of the person's page.
 */
async function openPerson(page, request) {
    await signInAsAdmin(page, request, AS_ADMIN);
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Sectioned') });
    const address = `/admin/people/${person.publicId}`;
    await openPage(page, address);
    return address;
}

test.describe('with script', () => {
    test('every section is on the page, one shown at a time, and each tab shows its own under the same head', async ({ page, request }) => {
        const address = await openPerson(page, request);
        const links = page.getByRole('navigation', { name: 'Sections of this page' });
        await page.evaluate(() => {
            window.mhNotLoaded = true;
            window.mhHead = document.getElementById('personHead');
        });
        for (const section of SECTIONS) {
            await expect(page.locator(`#${section.id}`)).toHaveCount(1);
        }
        await expect(page.locator('#overview')).toBeVisible();
        await expect(page.locator('#billing')).toBeHidden();

        for (const section of SECTIONS.slice(1)) {
            const tab = links.getByRole('tab', { name: section.name, exact: false });
            await tab.click();
            await expect(page).toHaveURL(new RegExp(`${address}#${section.id}$`));
            await expect(tab).toHaveAttribute('aria-selected', 'true');
            await expect(page.locator(`#${section.id}`)).toBeVisible();
            await expect(page.locator('#overview')).toBeHidden();
            expect(await page.evaluate(() => window.mhNotLoaded === true && window.mhHead === document.getElementById('personHead'))).toBe(true);
        }
        await page.reload();
        await expect(page.locator('#activity')).toBeVisible();
        await expect(page.locator('#tabStrip')).toHaveCount(0);
    });
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('each tab jumps to its section on the one page', async ({ page, request }) => {
        const address = await openPerson(page, request);
        const links = page.getByRole('navigation', { name: 'Sections of this page' });

        for (const section of SECTIONS) {
            await links.getByRole('tab', { name: section.name, exact: false }).click();
            await expect(page).toHaveURL(new RegExp(`${address}#${section.id}$`));
        }
    });
});
