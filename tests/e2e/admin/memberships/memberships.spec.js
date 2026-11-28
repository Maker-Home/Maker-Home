// The plans and memberships screens (docs/design.md MEM-3, MEM-6, D238, D317), on a desktop: New plan is a
// page under the record head, refused there in the server's words with what was typed kept, and made,
// landing on the plan's page, which is its form; a plan changed on its page by the head's Save, in place; the
// list of plans stepped through from a plan's page; the people on it reached from the plan's page, in the one
// list of people; and that list filtered by links, with nothing to submit. Assigning and ending a membership
// ask a recent reauthentication, in the dialog over the page; assignAndEnd.spec.js gives it.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a plan is made on a page of its own, and a number that cannot be sent is marked there', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Plan');

    await openPage(page, '/admin/plans');
    await page.getByTestId('newPlan').click();
    await expect(page).toHaveURL(/\/admin\/plans\/new$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('New plan');

    const form = page.getByTestId('planForm');
    await form.getByLabel('Name', { exact: true }).fill(name);
    await form.getByLabel('Price', { exact: true }).fill('25.005');
    const currency = form.getByLabel('Currency');
    if (await currency.count() > 0) {
        await currency.fill('USD');
    }
    await form.getByText('Every month').click();
    await form.getByLabel('People it covers').fill('1');
    await form.getByLabel('Grace period, in days').fill('14');
    await form.getByLabel('An admin approves each new membership before it starts').check();
    await page.getByTestId('recordHead').getByRole('button', { name: 'Create' }).click();

    await expect(page.getByTestId('planRefused')).toBeVisible();
    await expect(page.getByText('Enter an amount, with at most 2 decimal places.')).toBeVisible();
    await expect(form.getByLabel('Name', { exact: true })).toHaveValue(name);
    await expect(page).toHaveURL(/\/admin\/plans\/new$/);

    await form.getByLabel('Price', { exact: true }).fill('25.00');
    await page.getByTestId('recordHead').getByRole('button', { name: 'Create' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The plan was created.');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    await expect(page.getByTestId('planForm').getByLabel('Price', { exact: true })).toHaveValue('25.00');
});

test('a plan is changed on its page by the head\'s Save, in place, and the people on it are one press away', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const plan = await runFixture(request, 'adminScreens', 'plan');

    await openPage(page, `/admin/plans/${plan.publicId}`);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    const form = page.getByTestId('planForm');
    const save = page.getByTestId('recordHead').getByTestId('save');
    await expect(save).toBeDisabled();
    await form.getByLabel('Price', { exact: true }).fill('31.00');
    await expect(page.getByTestId('unsavedChanges')).toHaveText('Unsaved changes');
    await save.click();
    // Save acts in place: the page is not loaded again, and a notice says it.
    await expect(page.getByTestId('notice').filter({ hasText: 'The plan was changed.' })).toBeVisible();
    await expect(form.getByLabel('Price', { exact: true })).toHaveValue('31.00');
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);

    await page.getByTestId('planMemberships').click();
    await expect(page).toHaveURL(new RegExp(`/admin/people\\?planId=${plan.publicId}$`));
    await expect(page.getByTestId('noPeople')).toContainText('No results.');

    // A standing picked is sent with the plan by the bar's one Apply.
    const standing = page.getByTestId('pill-standing');
    await standing.locator('summary').click();
    await standing.getByLabel('Lapsed').check();
    await page.getByTestId('apply').click();
    await expect(page).toHaveURL(new RegExp(`standing=lapsed&planId=${plan.publicId}$`));
    await expect(page.getByTestId('pill-standing').locator('summary')).toHaveText('Standing: Lapsed');
    await page.getByRole('link', { name: 'Show everyone' }).click();
    await expect(page).toHaveURL(/\/admin\/people$/);
});

test('a plan opened from the list steps through it, and Back leads to the list', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await runFixture(request, 'adminScreens', 'plan');

    await openPage(page, '/admin/plans');
    await page.getByTestId('planLink').first().click();
    await expect(page).toHaveURL(/\/admin\/plans\/\w+\?from=/);
    const stepping = page.getByTestId('stepping');
    await expect(stepping).toContainText(/1 of \d+/);
    await stepping.getByTestId('back').click();
    await expect(page).toHaveURL(/\/admin\/plans$/);
});
