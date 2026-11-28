// A person's page is one page in sections under its head (resources/views/admin/people/show.blade.php,
// public/assets/recordHead.js): on a sample person's page every section stands when it opens, each link
// of the head scrolls to its section without loading the page, the address keeps the page's own with the
// section's fragment, the link of the section in view is marked, and the head stays the same node. With
// script off each link jumps to its section.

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
    { name: 'Registrations', id: 'registrations' },
    { name: 'Messages', id: 'messages' },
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
    test('every section is on the page and each link scrolls to its own under the same head', async ({ page, request }) => {
        const address = await openPerson(page, request);
        const links = page.getByRole('navigation', { name: 'Sections of this page' });
        await page.evaluate(() => {
            window.mhNotLoaded = true;
            window.mhHead = document.getElementById('personHead');
        });
        for (const section of SECTIONS) {
            await expect(page.locator(`#${section.id}`)).toHaveCount(1);
        }

        for (const section of SECTIONS.slice(1)) {
            await links.getByRole('link', { name: section.name, exact: false }).click();
            await expect(page).toHaveURL(new RegExp(`${address}#${section.id}$`));
            await expect(page.locator(`#${section.id}`)).toBeInViewport();
            expect(await page.evaluate(() => window.mhNotLoaded === true && window.mhHead === document.getElementById('personHead'))).toBe(true);
        }
        await expect(page.locator('#tabStrip')).toHaveCount(0);
    });
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('each link jumps to its section on the one page', async ({ page, request }) => {
        const address = await openPerson(page, request);
        const links = page.getByRole('navigation', { name: 'Sections of this page' });

        for (const section of SECTIONS) {
            await links.getByRole('link', { name: section.name, exact: false }).click();
            await expect(page).toHaveURL(new RegExp(`${address}#${section.id}$`));
        }
    });
});
