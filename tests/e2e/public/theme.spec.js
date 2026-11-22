// The site's theme a person chooses, Light, Dark or Auto (docs/design.md section 5.4): a visitor chooses it
// in the header's Theme menu, and the page changes at once, with no page loaded, and keeps it on the next
// page; Auto follows the browser's own setting and changes with it; and the approved sketches and the
// component page each pass axe, fit 360 pixels and carry the policy in the light theme, as their own specs
// hold them in the dark one (sketches.spec.js, home.spec.js).

import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

/** The pages held in the light theme: the approved sketches and the component page. */
const LIGHT_PAGES = [
    '/components/sketches/visitorHome',
    '/components/sketches/visitorPanel',
    '/components/sketches/memberPanel',
    '/components/sketches/memberHome',
    '/components/sketches/badge',
    '/components',
];

/**
 * Choose a theme in the visitor's Theme menu of the page shown, and wait until the frontend has kept it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {'light'|'dark'|'auto'} theme The theme.
 */
async function chooseTheme(page, theme) {
    const menu = page.getByTestId('themeMenu');
    await menu.locator('summary').click();
    const kept = page.waitForResponse((response) => new URL(response.url()).pathname === '/theme');
    await menu.getByTestId(`theme-${theme}`).click();
    await kept;
}

test('a visitor\'s choice changes the page at once with no page loaded and keeps it on the next page', async ({ page }) => {
    await page.goto('/components/sketches/visitorHome');
    const root = page.locator('html');
    await expect(root).toHaveAttribute('data-bs-theme', 'dark');
    let loads = 0;
    page.on('load', () => { loads += 1; });

    await chooseTheme(page, 'light');

    await expect(root).toHaveAttribute('data-bs-theme', 'light');
    await expect(page.getByTestId('themeMenu').getByTestId('theme-light')).toHaveAttribute('aria-pressed', 'true');
    expect(loads, 'no page was loaded').toBe(0);

    await page.goto('/components/sketches/visitorPanel');
    await expect(root).toHaveAttribute('data-bs-theme', 'light');
});

test('Auto follows the browser\'s own setting and changes with it without a reload', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'light' });
    await page.goto('/components/sketches/visitorHome');
    const root = page.locator('html');

    await chooseTheme(page, 'auto');
    await expect(root).toHaveAttribute('data-bs-theme', 'light');

    await page.emulateMedia({ colorScheme: 'dark' });
    await expect(root).toHaveAttribute('data-bs-theme', 'dark');

    await page.reload();
    await expect(root).toHaveAttribute('data-mh-theme', 'auto');
    await expect(root).toHaveAttribute('data-bs-theme', 'dark');
});

for (const address of LIGHT_PAGES) {
    test(`${address} passes the accessibility check, fits 360 pixels and carries the policy in the light theme`, async ({ page }) => {
        await page.goto('/components/sketches/visitorHome');
        await chooseTheme(page, 'light');

        await openPage(page, address);

        await expect(page.locator('html')).toHaveAttribute('data-bs-theme', 'light');
    });
}
