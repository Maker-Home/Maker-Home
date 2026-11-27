// The plans and memberships screens (docs/design.md MEM-3, MEM-6, D238), on a desktop: New plan opened
// in a modal from the plans, refused there in the server's words with what was typed kept, and made,
// landing on the plan with its price in whole units and in plain words; a plan changed on its page; the
// people on it reached from the plan's header, in the one list of people; and that list filtered by
// links, with nothing to submit. With script off New plan is the form's own page. Assigning and ending a membership ask a
// recent reauthentication, in the dialog over the page; assignAndEnd.spec.js gives it.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a plan is made in a modal over the plans, and a number that cannot be sent is marked there', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Plan');

    await openPage(page, '/admin/plans');
    await page.getByTestId('newPlan').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await expect(modal.getByRole('heading', { name: 'New plan' })).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/plans$/);

    const form = modal.getByTestId('planForm');
    await form.getByLabel('Name', { exact: true }).fill(name);
    await form.getByLabel('Price', { exact: true }).fill('25.005');
    await form.getByLabel('Currency').fill('USD');
    await form.getByText('Every month').click();
    await form.getByLabel('People it covers').fill('1');
    await form.getByLabel('Grace period, in days').fill('14');
    await form.getByLabel('An admin approves each new membership before it starts').check();
    await form.getByRole('button', { name: 'Create the plan' }).click();

    await expect(modal.getByTestId('refusal')).toBeVisible();
    await expect(modal.getByText('Enter an amount, with at most 2 decimal places.')).toBeVisible();
    await expect(modal.getByLabel('Name', { exact: true })).toHaveValue(name);
    await expect(page).toHaveURL(/\/admin\/plans$/);

    await modal.getByLabel('Price', { exact: true }).fill('25.00');
    await modal.getByRole('button', { name: 'Create the plan' }).click();

    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The plan was created.');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    await expect(page.getByTestId('price')).toHaveText('$25.00 a month');
});

test('a plan is changed, and the people on it are one press from its header', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const plan = await runFixture(request, 'adminScreens', 'plan');

    await openPage(page, `/admin/plans/${plan.publicId}`);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    const form = page.getByTestId('planForm');
    await form.getByLabel('Price', { exact: true }).fill('31.00');
    await form.getByRole('button', { name: 'Save the plan' }).click();
    // Save the plan acts in place: the page is not loaded again, and a notice says it.
    await expect(page.getByTestId('notice').filter({ hasText: 'The plan was changed.' })).toBeVisible();
    await expect(page.getByTestId('price')).toHaveText(/^\$31\.00 /);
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

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('New plan is the form\'s own page, and Cancel leads to the plans', async ({ page, request }) => {
        await signInAsAdmin(page, request, AS_ADMIN);

        await openPage(page, '/admin/plans');
        await page.getByTestId('newPlan').click();
        await expect(page).toHaveURL(/\/admin\/plans\/new$/);
        await expect(page.getByTestId('planForm')).toBeVisible();
        await page.getByTestId('planForm').getByRole('link', { name: 'Cancel' }).click();
        await expect(page).toHaveURL(/\/admin\/plans$/);
    });
});
