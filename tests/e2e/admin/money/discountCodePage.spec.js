// A discount code's page is its form (docs/design.md PAY-17, ADM-1, D317; docs/codingStandards.md, Pages,
// "A record's page that is its form is laid out one way"), tried as the admin who keeps the money:
//  1. opened from the list of codes, the head steps through it: Next leads to the code after, with the
//     place in the list, and Back leads to the list;
//  2. a claim released while the description holds text typed and not saved: no question is asked, the
//     text stays as typed, and the Save after it saves; and a claim released after a Save was refused:
//     the head still holds its changes, Save can be pressed, and leaving asks (both run where a code with
//     claims that count is listed, as on the development site, and are skipped where none is).

import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/discount-codes' };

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

test('a code opened from the list steps through it and Back leads to the list', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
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

/**
 * Open a code that has a claim that counts, where one is listed.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {number} claims How many claims that count it must have.
 * @returns {Promise<boolean>} Whether one was found.
 */
async function openCodeWithClaims(page, claims) {
    await page.goto('/admin/discount-codes');
    const codes = await page.getByTestId('codeLink').evaluateAll((links) => links.map((link) => link.getAttribute('href')));
    for (const href of codes) {
        await page.goto(href);
        if ((await page.getByTestId('releaseClaim').count()) >= claims) {
            return true;
        }
    }
    return false;
}

test('a claim released after a refused Save leaves the head holding its changes', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    test.skip(!(await openCodeWithClaims(page, 1)), 'No code here has a claim that counts.');
    const form = page.getByTestId('codeForm');

    await form.getByLabel('First day').fill('2030-06-01');
    await form.getByLabel('Last day').fill('2030-05-01');
    await page.getByTestId('save').click();
    await expect(form.getByLabel('Last day')).toHaveAttribute('aria-invalid', 'true');
    await page.getByTestId('releaseClaim').first().getByText('Release', { exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Release' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The use is released.' })).toBeVisible();

    await expect(page.getByTestId('save')).toBeEnabled();
    await expect(page.locator('#codeHead')).toHaveAttribute('data-mh-record-changed', '');
    await expect(form.getByLabel('Last day')).toHaveValue('2030-05-01');
});

test('a claim released over text typed leaves the text and the Save after it saves', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    test.skip(!(await openCodeWithClaims(page, 1)), 'No code here has a claim that counts.');
    let asked = false;
    page.on('dialog', async (dialog) => {
        asked = true;
        await dialog.dismiss();
    });
    const form = page.getByTestId('codeForm');
    const typed = `Typed before a release ${ownWord('RL')}`;

    await form.getByLabel('Description').fill(typed);
    await page.getByTestId('releaseClaim').first().getByText('Release', { exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Release' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The use is released.' })).toBeVisible();
    await expect(form.getByLabel('Description')).toHaveValue(typed);
    expect(asked, 'no question before the release').toBe(false);
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice').filter({ hasText: 'is saved.' })).toBeVisible();
    await expect(form.getByLabel('Description')).toHaveValue(typed);
});
