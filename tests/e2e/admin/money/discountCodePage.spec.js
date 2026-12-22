// A discount code's page is its form (docs/design.md PAY-17, ADM-1, D317; docs/codingStandards.md, Pages,
// "A record's page that is its form is laid out one way"), tried as the admin who keeps the money: opened
// from the list of codes, the head steps through it: Next leads to the code after, with the place in the
// list, and Back leads to the list.

import { expect, test } from '../../helpers/watch.js';
import { ownWord } from '../adminSession.js';

/**
 * Make a code on the new code's page, and stay on its page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} code The code's text.
 * @returns {Promise<void>}
 */
async function makeCode(page, code) {
    await page.goto('/admin/discount-codes/new');
    await page.getByRole('textbox', { name: 'Code' }).fill(code);
    await page.getByLabel('Description').fill('A sample discount');
    await page.getByLabel('Amount, in USD').fill('5');
    await page.getByTestId('save').click();
    await expect(page.getByTestId('codeStatus')).toBeVisible();
}

test('a code opened from the list steps through it and Back leads to the list', async ({ page }) => {
    await makeCode(page, ownWord('ST').toUpperCase());
    await makeCode(page, ownWord('ST').toUpperCase());

    await page.goto('/admin/discount-codes');
    await page.getByTestId('codeLink').first().click();
    await expect(page.getByTestId('place')).toHaveText(/^1 of \d+$/);
    const first = page.url();

    await page.getByTestId('next').click();
    await expect(page.getByTestId('place')).toHaveText(/^2 of \d+$/);
    expect(page.url()).not.toBe(first);
    await page.getByTestId('previous').click();
    await expect(page.getByTestId('place')).toHaveText(/^1 of \d+$/);
    await page.getByTestId('back').click();
    await expect(page).toHaveURL(/\/admin\/discount-codes$/);
});
