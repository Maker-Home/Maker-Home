// A discount code's page is its form (docs/design.md PAY-17, ADM-1, D317; docs/codingStandards.md, Pages,
// "A record's page that is its form is laid out one way"), tried as the admin who keeps the money:
//  1. opened from the list of codes, the head steps through it: Next leads to the code after, with the
//     place in the list, and Back leads to the list;
//  2. a field changed lights Save and "Unsaved changes", and Save keeps the value with a notice;
//  3. a last day before the first is refused at the Last day field, in the server's words, with what was
//     typed kept and Save still to press;
//  4. End now, in More, asks first and ends the code: the status reads Ended and End now is gone;
//  5. a claim released while the description holds text typed and not saved: no question is asked, the
//     text stays as typed, and the Save after it saves; and a claim released after a Save was refused:
//     the head still holds its changes, Save can be pressed, and leaving asks (both run where a code with
//     claims that count is listed, as on the development site, and are skipped where none is);
//  6. New discount code is a page: a code too short is refused at its field with the rest kept, and
//     Create leads to the new code's page.
// The frontend's own tests hold what each press sends (tests/Feature/Admin/Money/DiscountCodePageTest.php).

import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/discountCodes' };

/**
 * Make a code on the new code's page, and stay on its page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} code The code's text.
 * @returns {Promise<void>}
 */
async function makeCode(page, code) {
    await page.goto('/admin/discountCodes/new');
    await page.getByLabel('Code').fill(code);
    await page.getByLabel('Description').fill('A sample discount');
    await page.getByLabel('Amount, in USD').fill('5');
    await page.getByTestId('save').click();
    await expect(page.getByTestId('codeStatus')).toBeVisible();
}

test('a code opened from the list steps through it and Back leads to the list', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await makeCode(page, ownWord('ST').toUpperCase());
    await makeCode(page, ownWord('ST').toUpperCase());

    await page.goto('/admin/discountCodes');
    await page.getByTestId('codeLink').first().click();
    await expect(page.getByTestId('place')).toHaveText(/^1 of \d+$/);
    const first = page.url();

    await page.getByTestId('next').click();
    await expect(page.getByTestId('place')).toHaveText(/^2 of \d+$/);
    expect(page.url()).not.toBe(first);
    await page.getByTestId('previous').click();
    await expect(page.getByTestId('place')).toHaveText(/^1 of \d+$/);
    await page.getByTestId('back').click();
    await expect(page).toHaveURL(/\/admin\/discountCodes$/);
});

test('a field changed is saved by the head, and a refusal stands at its field with what was typed', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await makeCode(page, ownWord('SV').toUpperCase());
    const form = page.getByTestId('codeForm');

    await expect(page.getByTestId('save')).toBeDisabled();
    await form.getByLabel('Description').fill('A sample discount, saved');
    await expect(page.getByTestId('save')).toBeEnabled();
    await page.getByTestId('save').click();
    await expect(page.getByTestId('notice').filter({ hasText: 'is saved.' })).toBeVisible();
    await expect(form.getByLabel('Description')).toHaveValue('A sample discount, saved');

    await form.getByLabel('Description').fill('Typed and refused');
    await form.getByLabel('First day').fill('2030-06-01');
    await form.getByLabel('Last day').fill('2030-05-01');
    await page.getByTestId('save').click();
    await expect(form.getByLabel('Last day')).toHaveAttribute('aria-invalid', 'true');
    await expect(form).toContainText('A code ends on or after the day it starts.');
    await expect(form.getByLabel('Description')).toHaveValue('Typed and refused');
    await expect(page.getByTestId('save')).toBeEnabled();
});

test('End now asks first and ends the code', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await makeCode(page, ownWord('EN').toUpperCase());

    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('endCode').getByText('End now', { exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'End now' }).click();
    await expect(page.getByTestId('codeStatus')).toHaveText('Ended');
    await expect(page.getByTestId('endCode')).toHaveCount(0);
    await expect(page.getByTestId('endedAt')).toBeVisible();
});

/**
 * Open a code that has a claim that counts, where one is listed.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {number} claims How many claims that count it must have.
 * @returns {Promise<boolean>} Whether one was found.
 */
async function openCodeWithClaims(page, claims) {
    await page.goto('/admin/discountCodes');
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

test('New discount code is a page whose refusal keeps what was typed', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await page.getByTestId('createCode').click();
    await expect(page).toHaveURL(/\/admin\/discountCodes\/new$/);
    await expect(page.getByTestId('save')).toHaveText('Create');

    await page.getByLabel('Code').fill('AB');
    await page.getByLabel('Description').fill('Kept after a refusal');
    await page.getByLabel('Amount, in USD').fill('5');
    await page.getByTestId('save').click();
    await expect(page.getByText('Enter six to forty letters, digits and dashes.')).toBeVisible();
    await expect(page.getByLabel('Description')).toHaveValue('Kept after a refusal');

    await page.getByLabel('Code').fill(ownWord('NW').toUpperCase());
    await page.getByTestId('save').click();
    await expect(page).toHaveURL(/\/admin\/discountCodes\/[A-Za-z0-9]{22,64}$/);
    await expect(page.getByTestId('codeForm').getByLabel('Description')).toHaveValue('Kept after a refusal');
});
