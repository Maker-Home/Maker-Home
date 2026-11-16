// The search box in the admin's header (docs/design.md D212), driven as an admin does: words typed show
// what was found under the box as the person types, the arrow keys move into the lines and back, Enter
// opens a line, Escape closes them, and Enter in the box opens the results page. "Go to" comes from the
// admin's own menu, so it answers whether or not the stage has a search plugin in use. With script off the
// box is a plain form that opens the results page. At 360 pixels the header holds a link to the results
// page in place of the box, and that page holds the box at full width.

import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

test('words typed in the box show the menu entries they match under it, and the keys move through them', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/search' });
    await openPage(page, '/admin/search');
    const box = page.getByTestId('searchBox');
    const field = box.getByRole('combobox', { name: 'Search' });

    await field.fill('home');
    const under = box.getByTestId('goToLine').filter({ hasText: 'Home' });
    await expect(under).toHaveCount(1);
    await expect(field).toHaveAttribute('aria-expanded', 'true');
    await checkAccessibility(page);

    await field.press('ArrowDown');
    await expect(box.getByRole('link').first()).toBeFocused();
    await page.keyboard.press('ArrowUp');
    await expect(field).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(box.getByTestId('goToLine')).toHaveCount(0);
    await expect(field).toHaveAttribute('aria-expanded', 'false');
    await expect(field).toBeFocused();

    await field.fill('h');
    await expect(box.getByTestId('goToLine')).toHaveCount(0);
    await field.fill('home');
    await expect(under).toHaveCount(1);
    await under.focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/admin$/);
});

test('Enter in the box opens the results page with the words, the box at full width and Go to', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/search' });
    const field = page.getByTestId('searchBox').getByRole('combobox', { name: 'Search' });

    await field.fill('home');
    await field.press('Enter');

    await expect(page).toHaveURL(/\/admin\/search\?search=home$/);
    await expect(page.getByRole('heading', { name: 'Search', level: 1 })).toBeVisible();
    await expect(page.getByLabel('Words to find')).toHaveValue('home');
    await expect(page.getByTestId('searchResults').getByTestId('goToLine').filter({ hasText: 'Home' })).toHaveCount(1);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});

test('at 360 pixels the header holds a link to the results page, which holds the box', async ({ page, request }) => {
    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await signInAsAdmin(page, request, { path: '/admin' });

    await expect(page.getByTestId('searchBox')).toBeHidden();
    await page.getByTestId('searchLink').click();
    await expect(page).toHaveURL(/\/admin\/search$/);
    await page.getByLabel('Words to find').fill('home');
    await page.getByRole('button', { name: 'Search' }).click();
    await expect(page.getByTestId('goToLine').filter({ hasText: 'Home' })).toHaveCount(1);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the box is a plain form whose Enter opens the results page', async ({ page, request }) => {
        await signInAsAdmin(page, request, { path: '/admin/search' });
        const field = page.getByTestId('searchBox').getByRole('searchbox', { name: 'Search' });

        await field.fill('home');
        await field.press('Enter');

        await expect(page).toHaveURL(/\/admin\/search\?search=home$/);
        await expect(page.getByTestId('searchResults').getByTestId('goToLine').filter({ hasText: 'Home' })).toHaveCount(1);
        await expect(page.getByTestId('searchBox').getByTestId('goToLine')).toHaveCount(0);
    });
});
