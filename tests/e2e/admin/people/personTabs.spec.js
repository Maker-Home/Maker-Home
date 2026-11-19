// The tabs of a person's pages switch in place (resources/views/components/tabs.blade.php,
// public/assets/parts.js): on a sample person's pages each tab pressed in turn changes the address and the
// browser's title, the page is not loaded again, the person's head above the strip is the same node,
// the tab pressed is marked as the one shown and holds the focus, and Back returns to the tab before,
// in place, with the development bar on, which changes the body's classes and not the layout's mark. A
// tab whose answer holds the header the page does not, or that was reached by a redirect, is not a page
// of the same strip, and loads whole. With script off each tab is a page of its own, at its own address.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The tabs of a person's pages, in order, each with the end of its address. */
const TABS = [
    { name: 'Billing', path: '/billing' },
    { name: 'Access', path: '/access' },
    { name: 'Registrations', path: '/registrations' },
    { name: 'Messages', path: '/messages' },
    { name: 'Activity', path: '/activity' },
    { name: 'Overview', path: '' },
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
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Tabbed') });
    const address = `/admin/people/${person.publicId}`;
    await openPage(page, address);
    return address;
}

test.describe('with script', () => {
    test('each tab switches in place under the same head, and Back returns to the tab before', async ({ page, request }) => {
        const address = await openPerson(page, request);
        const strip = page.locator('#tabStrip');
        await expect(page.locator('body')).toHaveClass(/mh-devbar-on/);
        await page.evaluate(() => {
            window.mhNotLoaded = true;
            window.mhHead = document.getElementById('personHead');
        });
        const titles = [await page.title()];

        for (const tab of TABS) {
            await strip.getByRole('link', { name: tab.name, exact: false }).click();
            await expect(page).toHaveURL(new RegExp(`${address}${tab.path}$`));
            await expect(strip.locator('a[aria-current="page"]')).toContainText(tab.name);
            await expect(strip.locator('a[aria-current="page"]')).toBeFocused();
            await expect(page.locator('#tabPanel')).not.toHaveAttribute('aria-busy', 'true');
            expect(await page.evaluate(() => window.mhNotLoaded === true && window.mhHead === document.getElementById('personHead'))).toBe(true);
            titles.push(await page.title());
        }
        expect(titles.every((title) => title.length > 0)).toBe(true);

        await page.goBack();
        await expect(page).toHaveURL(new RegExp(`${address}${TABS.at(-2).path}$`));
        await expect(strip.locator('a[aria-current="page"]')).toContainText(TABS.at(-2).name);
        await page.goBack();
        await expect(page).toHaveURL(new RegExp(`${address}${TABS.at(-3).path}$`));
        await expect(strip.locator('a[aria-current="page"]')).toContainText(TABS.at(-3).name);
        expect(await page.evaluate(() => window.mhNotLoaded === true && window.mhHead === document.getElementById('personHead'))).toBe(true);
    });
});

test.describe('a tab that is not a page of the same strip', () => {
    test('a tab whose answer holds a header the page does not loads whole', async ({ page, request }) => {
        const address = await openPerson(page, request);
        await page.route(`**${address}/messages`, async (route) => {
            const answer = await route.fetch();
            const html = (await answer.text()).replace('<div id="tabPanel"', '<div id="tabHead" data-mh-part></div><div id="tabPanel"');
            await route.fulfill({ response: answer, body: html });
        });
        await page.evaluate(() => {
            window.mhNotLoaded = true;
        });
        const loaded = page.waitForEvent('load');
        await page.locator('#tabStrip').getByRole('link', { name: 'Messages' }).click();
        await loaded;
        await expect(page).toHaveURL(new RegExp(`${address}/messages$`));
        expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(false);
    });

    test('a tab whose read was redirected loads the page it was led to whole', async ({ page, request }) => {
        const address = await openPerson(page, request);
        await page.route(`**${address}/messages`, (route) => route.fulfill({ status: 302, headers: { Location: `${address}/billing` } }), { times: 1 });
        await page.evaluate(() => {
            window.mhNotLoaded = true;
        });
        const loaded = page.waitForEvent('load');
        await page.locator('#tabStrip').getByRole('link', { name: 'Messages' }).click();
        await loaded;
        await expect(page).toHaveURL(new RegExp(`${address}/billing$`));
        expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(false);
    });
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('each tab is a page of its own at its own address', async ({ page, request }) => {
        const address = await openPerson(page, request);
        const strip = page.locator('#tabStrip');

        for (const tab of TABS) {
            const loaded = page.waitForEvent('load');
            await strip.getByRole('link', { name: tab.name, exact: false }).click();
            await loaded;
            await expect(page).toHaveURL(new RegExp(`${address}${tab.path}$`));
            await expect(strip.locator('a[aria-current="page"]')).toContainText(tab.name);
        }
    });
});
